<?php

declare(strict_types=1);

namespace Manuxi\SuluBlockValidationBundle\Tests\Command;

use Manuxi\SuluBlockValidationBundle\Command\FormSchemaCommand;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TypedFormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\XmlTemplateFormMetadataLoader;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\AllOfsMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\ArrayMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\ConstMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\IfThenElseMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\PropertyMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\RefSchemaMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\SchemaMetadata;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class FormSchemaCommandTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (\is_file($file)) {
                \unlink($file);
            }
        }
        $this->files = [];
    }

    public function testItNeedsTheAdminContext(): void
    {
        $tester = new CommandTester(new FormSchemaCommand(null));
        $tester->execute([], ['capture_stderr_separately' => true]);

        $this->assertStringContainsString('admin context', $this->errorsOfAFailure($tester));
    }

    public function testAnUnknownTemplateIsReported(): void
    {
        $tester = $this->execute(['template' => 'unknown']);

        $this->assertStringContainsString('No template "unknown" of type "page". Known: default', $this->errorsOfAFailure($tester));
    }

    public function testTheSchemaIsPrintedToStdoutAsItIs(): void
    {
        $tester = $this->execute([], new SchemaMetadata([new PropertyMetadata('<info>title', true)]));

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame('', $tester->getErrorOutput());
        $schema = \json_decode($tester->getDisplay(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(['<info>title'], $schema['required']);
    }

    public function testDataThatMatchesTheSchemaIsValid(): void
    {
        $tester = $this->check($this->file('{"title": "Hello"}'));

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('The data is valid.', $tester->getDisplay());
        $this->assertSame('', $tester->getErrorOutput());
    }

    public function testAByteOrderMarkIsIgnored(): void
    {
        $tester = $this->check($this->file("\xEF\xBB\xBF" . '{"title": "Hello"}'));

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('The data is valid.', $tester->getDisplay());
    }

    public function testAMissingFileIsReported(): void
    {
        $errors = $this->errorsOfAFailure($this->check(__DIR__ . '/does-not-exist.json'));

        $this->assertStringContainsString('does not exist or cannot be read', $errors);
        $this->assertStringNotContainsString('does not match', $errors);
    }

    public function testADirectoryIsReportedAsNotReadable(): void
    {
        $errors = $this->errorsOfAFailure($this->check(__DIR__));

        $this->assertStringContainsString('does not exist or cannot be read', $errors);
    }

    /**
     * @dataProvider brokenJson
     */
    public function testAFileThatIsNoJsonIsReported(string $content): void
    {
        $errors = $this->errorsOfAFailure($this->check($this->file($content)));

        $this->assertStringContainsString('is not valid JSON: Syntax error', $errors);
        $this->assertStringNotContainsString('UTF-8', $errors);
        $this->assertStringNotContainsString('does not match', $errors);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function brokenJson(): iterable
    {
        yield 'trailing comma' => ['{"title": "Hello",}'];
        yield 'empty file' => [''];
        yield 'no JSON at all' => ['title: Hello'];
    }

    public function testAFileInAnotherEncodingIsReported(): void
    {
        // "ä" as Latin-1
        $errors = $this->errorsOfAFailure($this->check($this->file("{\"title\": \"\xE4\"}")));

        $this->assertStringContainsString('is not valid JSON', $errors);
        $this->assertStringContainsString('(the file must be UTF-8)', $errors);
    }

    /**
     * @dataProvider dataThatDoesNotMatch
     */
    public function testDataThatDoesNotMatchTheSchemaIsReported(string $content): void
    {
        $errors = $this->errorsOfAFailure($this->check($this->file($content)));

        $this->assertStringContainsString('does not match the schema of the template "default" of type "page"', $errors);
        $this->assertStringNotContainsString('JSON:', $errors);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dataThatDoesNotMatch(): iterable
    {
        yield 'mandatory field is missing' => ['{}'];
        // valid JSON, so it is no syntax problem of the file
        yield 'JSON null' => ['null'];
    }

    public function testAMissingFieldIsNamedWithItsPath(): void
    {
        $errors = $this->errorsOfAFailure($this->check($this->file('{"title": "Hello", "blocks": [{"columns": 2}, {}]}')));

        $this->assertStringContainsString('/blocks/1: The required properties (columns) are missing', $errors);
    }

    public function testAMissingFieldInAGlobalBlockIsNamed(): void
    {
        $errors = $this->errorsOfAFailure($this->check($this->file('{"title": "Hello", "quotes": [{"type": "quote"}]}')));

        $this->assertStringContainsString('/quotes/0: The required properties (text) are missing', $errors);
    }

    public function testNamesInTheErrorsAreNoStyleTags(): void
    {
        $schema = new SchemaMetadata([new PropertyMetadata('<info>title', true)]);

        $errors = $this->errorsOfAFailure($this->check($this->file('{}'), $schema));

        $this->assertStringContainsString('(<info>title) are missing', $errors);
    }

    private function check(string $file, ?SchemaMetadata $schema = null): CommandTester
    {
        return $this->execute(['--check' => $file], $schema);
    }

    /**
     * Runs the command with a page template "default" and a global block "quote".
     *
     * @param array<string, string> $input
     */
    private function execute(array $input, ?SchemaMetadata $schema = null): CommandTester
    {
        $schema ??= new SchemaMetadata([
            new PropertyMetadata('title', true),
            new PropertyMetadata('blocks', false, new ArrayMetadata(new SchemaMetadata([new PropertyMetadata('columns', true)]))),
            // a global block as Sulu maps it: a reference into the definitions, chosen by the type of the entry
            new PropertyMetadata('quotes', false, new ArrayMetadata(new AllOfsMetadata([
                new IfThenElseMetadata(
                    new SchemaMetadata([new PropertyMetadata('type', true, new ConstMetadata('quote'))]),
                    new RefSchemaMetadata('#/definitions/quote'),
                ),
            ]))),
        ]);
        $pages = $this->typedForm('default', $schema);
        $blocks = $this->typedForm('quote', new SchemaMetadata([new PropertyMetadata('text', true)]));

        $loader = $this->createMock(XmlTemplateFormMetadataLoader::class);
        $loader->method('getMetadata')->willReturnCallback(static fn (string $key) => match ($key) {
            'page' => $pages,
            'block' => $blocks,
            default => null,
        });

        $tester = new CommandTester(new FormSchemaCommand($loader));
        $tester->execute($input, ['capture_stderr_separately' => true]);

        return $tester;
    }

    private function typedForm(string $key, SchemaMetadata $schema): TypedFormMetadata
    {
        $form = new FormMetadata();
        $form->setSchema($schema);
        $typed = new TypedFormMetadata();
        $typed->addForm($key, $form);

        return $typed;
    }

    private function file(string $content): string
    {
        $file = \tempnam(\sys_get_temp_dir(), 'bv');
        $this->assertNotFalse($file);
        \file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    /**
     * Expects a failed run that only wrote to stderr, and returns that output without the line breaks and the padding of
     * the message blocks.
     */
    private function errorsOfAFailure(CommandTester $tester): string
    {
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertSame('', $tester->getDisplay());

        return (string) \preg_replace('/\s+/', ' ', $tester->getErrorOutput());
    }
}
