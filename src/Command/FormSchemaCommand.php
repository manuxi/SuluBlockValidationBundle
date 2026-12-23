<?php

declare(strict_types=1);

namespace Manuxi\SuluBlockValidationBundle\Command;

use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\XmlTemplateFormMetadataLoader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prints the JSON schema the admin validates a template form against, or checks data against it (bin/adminconsole).
 *
 *   sulu:block-validation:schema page default                       the schema of the page template "default"
 *   sulu:block-validation:schema page default --check=data.json     validate the JSON file (the content of a page)
 *
 * The check needs opis/json-schema (the validator is not a requirement of the bundle).
 * Errors are written to stderr, stdout only gets the schema or the success message.
 */
#[AsCommand(name: 'sulu:block-validation:schema', description: 'Print the JSON schema of a template form, or validate data against it')]
final class FormSchemaCommand extends Command
{
    public function __construct(
        private readonly ?XmlTemplateFormMetadataLoader $loader = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('type', InputArgument::OPTIONAL, 'Kind of template (page, snippet, article ...)', 'page')
            ->addArgument('template', InputArgument::OPTIONAL, 'Template key', 'default')
            ->addOption('check', null, InputOption::VALUE_REQUIRED, 'JSON file with the form data to validate');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $errorIo = $io->getErrorStyle();
        $type = (string) $input->getArgument('type');
        $template = (string) $input->getArgument('template');

        if (null === $this->loader) {
            $errorIo->error('The admin context is needed: run bin/adminconsole.');

            return Command::FAILURE;
        }

        $typed = $this->loader->getMetadata($type);
        $forms = $typed?->getForms() ?? [];
        $form = $forms[$template] ?? null;
        if (null === $form) {
            $errorIo->error(\sprintf('No template "%s" of type "%s". Known: %s', $template, $type, \implode(', ', \array_keys($forms))));

            return Command::FAILURE;
        }

        $schema = \json_decode((string) \json_encode($form->getSchema()->toJsonSchema()));
        // the global blocks (type="main-...") are definitions of the schema; the admin adds them when it sends the metadata
        $schema->definitions = new \stdClass();
        foreach ($this->loader->getMetadata('block')?->getForms() ?? [] as $blockKey => $blockForm) {
            $schema->definitions->{$blockKey} = \json_decode((string) \json_encode($blockForm->getSchema()->toJsonSchema()));
        }
        $check = $input->getOption('check');
        if (null === $check) {
            // raw: a value of the schema like "<info>" is not a style tag of the console
            $output->writeln((string) \json_encode($schema, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);

            return Command::SUCCESS;
        }

        if (!\class_exists(Validator::class)) {
            $errorIo->error('The check needs a JSON schema validator: composer require --dev opis/json-schema');

            return Command::FAILURE;
        }

        $file = (string) $check;
        $content = \is_file($file) && \is_readable($file) ? \file_get_contents($file) : false;
        if (false === $content) {
            $errorIo->error(\sprintf('The file "%s" does not exist or cannot be read.', $file));

            return Command::FAILURE;
        }

        // editors on Windows like to write a byte order mark, which json_decode() does not accept
        if (\str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = \substr($content, 3);
        }

        try {
            $data = \json_decode($content, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $hint = \JSON_ERROR_UTF8 === $e->getCode() ? ' (the file must be UTF-8)' : '';
            $errorIo->error(\sprintf('The file "%s" is not valid JSON: %s%s', $file, $e->getMessage(), $hint));

            return Command::FAILURE;
        }

        $error = (new Validator(null, 20))->validate($data, $schema)->error();
        if (null === $error) {
            $io->success('The data is valid.');

            return Command::SUCCESS;
        }

        $errorIo->error(\sprintf('The data does not match the schema of the template "%s" of type "%s".', $template, $type));
        // one line per failed rule, with the path in the data: errors inside blocks are nested deeply
        foreach ((new ErrorFormatter())->format($error) as $path => $messages) {
            foreach ($messages as $message) {
                // names and values come from the template and the data, they are no style tags
                $errorIo->writeln(OutputFormatter::escape(' - ' . $path . ': ' . $message));
            }
        }

        return Command::FAILURE;
    }
}
