<?php

declare(strict_types=1);

namespace Manuxi\SuluBlockValidationBundle\Tests\Command;

use Manuxi\SuluBlockValidationBundle\Command\FormSchemaCommand;
use PHPUnit\Framework\TestCase;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\FormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\TypedFormMetadata;
use Sulu\Bundle\AdminBundle\Metadata\FormMetadata\XmlTemplateFormMetadataLoader;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\ArrayMetadata;
use Sulu\Bundle\AdminBundle\Metadata\SchemaMetadata\PropertyMetadata;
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
            @unlink($file);
        }
        $this->files = [];
    }

    public function testItNeedsTheAdminContext(): void
    {
        $tester = new CommandTester(new FormSchemaCommand(null));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('admin context', $tester->getDisplay());
    }

    public function testDataThatMatchesTheSchemaIsValid(): void
    {
        $tester = $this->check($this->file('{"title": "Hello"}'));

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString('The data is valid.', $this->display($tester));
    }

    public function testAMissingFileIsReported(): void
    {
        $tester = $this->check(__DIR__ . '/does-not-exist.json');

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('does not exist or cannot be read', $this->display($tester));
        $this->assertStringNotContainsString('does not match', $this->display($tester));
    }

    public function testADirectoryIsReportedAsNotReadable(): void
    {
        $tester = $this->check(__DIR__);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('does not exist or cannot be read', $this->display($tester));
    }

    /**
     * @dataProvider brokenJson
     */
    public function testAFileThatIsNoJsonIsReported(string $content): void
    {
        $tester = $this->check($this->file($content));

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('is not valid JSON: Syntax error', $this->display($tester));
        $this->assertStringNotContainsString('does not match', $this->display($tester));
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

    /**
     * @dataProvider dataThatDoesNotMatch
     */
    public function testDataThatDoesNotMatchTheSchemaIsReported(string $content): void
    {
        $tester = $this->check($this->file($content));

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('does not match the schema of the template "default"', $this->display($tester));
        $this->assertStringNotContainsString('JSON:', $this->display($tester));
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
        $tester = $this->check($this->file('{"title": "Hello", "blocks": [{"columns": 2}, {}]}'));

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('/blocks/1: The required properties (columns) are missing', $this->display($tester));
    }

    private function check(string $file): CommandTester
    {
        $form = new FormMetadata();
        $form->setSchema(new SchemaMetadata([
            new PropertyMetadata('title', true),
            new PropertyMetadata('blocks', false, new ArrayMetadata(new SchemaMetadata([new PropertyMetadata('columns', true)]))),
        ]));
        $typed = new TypedFormMetadata();
        $typed->addForm('default', $form);

        $loader = $this->createMock(XmlTemplateFormMetadataLoader::class);
        $loader->method('getMetadata')->willReturnCallback(static fn (string $key) => 'page' === $key ? $typed : null);

        $tester = new CommandTester(new FormSchemaCommand($loader));
        $tester->execute(['--check' => $file]);

        return $tester;
    }

    private function file(string $content): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'bv');
        file_put_contents($file, $content);
        $this->files[] = $file;

        return $file;
    }

    /** The output without the line breaks and the padding of the message blocks. */
    private function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
