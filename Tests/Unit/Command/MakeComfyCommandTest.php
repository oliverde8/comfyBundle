<?php

declare(strict_types=1);

namespace oliverde8\ComfyBundle\Tests\Unit\Command;

use oliverde8\ComfyBundle\Command\MakeComfyCommand;
use oliverde8\ComfyBundle\DependencyInjection\Compiler\ConfigPass;
use oliverde8\ComfyBundle\Manager\ConfigManager;
use oliverde8\ComfyBundle\Manager\ConfigManagerInterface;
use oliverde8\ComfyBundle\Model\ConfigInterface;
use oliverde8\ComfyBundle\Model\TextConfig;
use oliverde8\ComfyBundle\Resolver\SimpleScopeResolver;
use oliverde8\ComfyBundle\Tests\Fixtures\InMemoryStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Component\Yaml\Yaml;

class MakeComfyCommandTest extends TestCase
{
    private string $projectDir;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/comfy-' . bin2hex(random_bytes(8));
        $this->tester = new CommandTester(new MakeComfyCommand($this->projectDir, 'fr'));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectDir);
    }

    public function testGeneratedServiceAndTranslationsUseThePrintedName(): void
    {
        $messages = "$this->projectDir/translations/messages.fr.yaml";
        $original = "# Keep this comment\nexisting: 'Welcome'";
        (new Filesystem())->dumpFile($messages, $original);

        $this->tester->execute([
            'path' => 'site/contact_name',
            '--name' => 'Contact',
            '--description' => "Label: owner's name",
            '--default' => '@name %literal%',
        ]);
        $this->tester->assertCommandIsSuccessful();
        $this->assertStringEndsWith('Lazy name: $siteContactName', trim($this->tester->getDisplay()));

        $container = new ContainerBuilder();
        $container->register(ConfigManagerInterface::class, ConfigManager::class)
            ->setArguments([new SimpleScopeResolver('default', ['default' => 'Default']), new InMemoryStorage()]);
        $container->register(ValidatorInterface::class)->setFactory([Validation::class, 'createValidator']);
        $loader = new YamlFileLoader($container, new FileLocator("$this->projectDir/config/packages"));
        $loader->load('app.comfy.site.contact_name.yaml');
        (new ConfigPass())->process($container);
        $alias = ConfigInterface::class . ' $siteContactName';
        $container->getAlias($alias)->setPublic(true);
        $container->compile();

        $config = $container->get($alias);
        $this->assertInstanceOf(TextConfig::class, $config);
        $this->assertSame('site/contact_name', $config->getPath());
        $this->assertSame('@name %literal%', $config->get());
        $this->assertStringStartsWith($original, file_get_contents($messages));
        $catalogue = Yaml::parseFile($messages);
        $this->assertSame('Contact', $catalogue[$config->getName()]);
        $this->assertSame("Label: owner's name", $catalogue[$config->getDescription()]);
    }

    public function testRepeatDoesNotOverwriteEitherFile(): void
    {
        $input = ['path' => 'site/contact_email', '--type' => 'mail', '--locale' => ['en']];
        $this->tester->execute($input);
        $this->tester->assertCommandIsSuccessful();
        $service = "$this->projectDir/config/packages/app.comfy.site.contact_email.yaml";
        $messages = "$this->projectDir/translations/messages.en.yaml";
        $originalService = file_get_contents($service);
        $originalMessages = file_get_contents($messages);
        $this->assertStringContainsString('MailConfig', $originalService);
        $this->assertStringContainsString('Contact email', $originalMessages);

        $this->assertSame(Command::FAILURE, $this->tester->execute($input + ['--name' => 'Changed']));
        $this->assertSame($originalService, file_get_contents($service));
        $this->assertSame($originalMessages, file_get_contents($messages));
    }

    public function testAllLocalesAreCheckedBeforeWriting(): void
    {
        $fr = "$this->projectDir/translations/messages.fr.yml";
        $en = "$this->projectDir/translations/messages.en.yaml";
        $input = ['path' => 'site/title', '--locale' => ['en', 'fr']];
        (new Filesystem())->dumpFile($fr, 'app.comfy.site.title.name: Existing');
        $this->assertSame(Command::FAILURE, $this->tester->execute($input));
        $this->assertFileDoesNotExist($en);
        $this->assertDirectoryDoesNotExist("$this->projectDir/config");

        (new Filesystem())->dumpFile($fr, 'other: Bonjour');
        (new Filesystem())->dumpFile($en, "{}\n");
        $this->tester->execute($input);
        $this->tester->assertCommandIsSuccessful();
        $this->assertSame('Title', Yaml::parseFile($fr)['app.comfy.site.title.name']);
        $this->assertSame('Bonjour', Yaml::parseFile($fr)['other']);
        $this->assertSame('Title', Yaml::parseFile($en)['app.comfy.site.title.name']);
    }

    public static function invalidInput(): array
    {
        return [
            ['../outside', []],
            ['site//name', []],
            ['site/name', ['--locale' => ['../../outside']]],
            ['site/name', ['--type' => 'invalid']],
            ['comfy', []],
        ];
    }

    #[DataProvider('invalidInput')]
    public function testInvalidInputDoesNotWriteFiles(string $path, array $options): void
    {
        $this->assertSame(Command::INVALID, $this->tester->execute(['path' => $path] + $options));
        $this->assertDirectoryDoesNotExist($this->projectDir);
    }

    public function testRegisteredPathsAndAliasesAreProtected(): void
    {
        $config = $this->createStub(ConfigInterface::class);
        $config->method('getPath')->willReturn('site/name');
        $tester = new CommandTester(new MakeComfyCommand($this->projectDir, 'en', ['appTitle' => $config]));

        foreach (['site/name', 'site', 'site/name/child', 'app/title'] as $path) {
            $this->assertNotSame(Command::SUCCESS, $tester->execute(['path' => $path]));
        }
        $this->assertDirectoryDoesNotExist($this->projectDir);
    }

    public function testExistingUntaggedServicesAndAliasesAreProtected(): void
    {
        $container = new ContainerBuilder();
        $container->register(ConfigManagerInterface::class, ConfigManager::class);
        $container->register('app.comfy.site.name', \stdClass::class);
        $container->setAlias('app.comfy.site.title', 'app.comfy.site.name');
        $container->register(MakeComfyCommand::class)
            ->setArguments([$this->projectDir, 'fr'])
            ->setPublic(true);
        (new ConfigPass())->process($container);
        $container->compile();
        $tester = new CommandTester($container->get(MakeComfyCommand::class));

        foreach (['site/name', 'site/title'] as $path) {
            $this->assertSame(Command::FAILURE, $tester->execute(['path' => $path]));
        }
        $this->assertDirectoryDoesNotExist($this->projectDir);
    }

    public function testInvalidOrConflictingTranslationsArePreserved(): void
    {
        $messages = "$this->projectDir/translations/messages.fr.yaml";
        foreach (['broken: [', 'app.comfy.site.title.name: Existing', "app.comfy:\n  site.title.description: Existing"] as $yaml) {
            (new Filesystem())->dumpFile($messages, $yaml);
            $this->assertSame(Command::FAILURE, $this->tester->execute(['path' => 'site/title']));
            $this->assertSame($yaml, file_get_contents($messages));
            $this->assertDirectoryDoesNotExist("$this->projectDir/config");
        }
    }

    public function testUnwritableTranslationDirectoryRollsBackService(): void
    {
        (new Filesystem())->dumpFile("$this->projectDir/translations", 'not a directory');
        $this->assertSame(Command::FAILURE, $this->tester->execute(['path' => 'site/title']));
        $this->assertFileDoesNotExist("$this->projectDir/config/packages/app.comfy.site.title.yaml");
    }

    public function testAmbiguousTranslationFilesAreLeftAlone(): void
    {
        $files = new Filesystem();
        $base = "$this->projectDir/translations/messages.fr";
        $files->dumpFile("$base.yaml", 'a: A');
        $files->dumpFile("$base.yml", 'b: B');

        $this->assertSame(Command::FAILURE, $this->tester->execute(['path' => 'site/title']));
        $this->assertSame('a: A', file_get_contents("$base.yaml"));
        $this->assertSame('b: B', file_get_contents("$base.yml"));
        $this->assertDirectoryDoesNotExist("$this->projectDir/config");
    }
}
