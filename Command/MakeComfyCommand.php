<?php

declare(strict_types=1);

namespace oliverde8\ComfyBundle\Command;

use oliverde8\ComfyBundle\DependencyInjection\Compiler\ConfigPass;
use oliverde8\ComfyBundle\Model\ConfigInterface;
use oliverde8\ComfyBundle\Model\JsonConfig;
use oliverde8\ComfyBundle\Model\MailConfig;
use oliverde8\ComfyBundle\Model\TextConfig;
use oliverde8\ComfyBundle\Model\UrlConfig;
use oliverde8\ComfyBundle\Model\YesNoConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

#[AsCommand(name: 'make:comfy', description: 'Create a Comfy config service and its translations.')]
final class MakeComfyCommand extends Command
{
    public const SERVICE_PREFIX = 'app.comfy.';

    private const TYPES = [
        'text' => TextConfig::class,
        'url' => UrlConfig::class,
        'mail' => MailConfig::class,
        'yes_no' => YesNoConfig::class,
        'json' => JsonConfig::class,
    ];

    /** @param array<string, ConfigInterface> $configs Configs indexed by their autowiring name. */
    public function __construct(
        private readonly string $projectDir,
        private readonly string $defaultLocale,
        private readonly array $configs = [],
        private readonly array $serviceIds = [],
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('path', InputArgument::REQUIRED, 'Config path, e.g. site/contact_email')
            ->addOption('type', null, InputOption::VALUE_REQUIRED, implode(', ', array_keys(self::TYPES)), 'text')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name')
            ->addOption('description', null, InputOption::VALUE_REQUIRED, 'Help text', '')
            ->addOption('default', null, InputOption::VALUE_REQUIRED, 'Raw default value')
            ->addOption(
                'locale',
                null,
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Translation locale (repeat for multiple locales)',
                [$this->defaultLocale]
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = $input->getArgument('path');
        $locales = array_unique($input->getOption('locale'));
        $type = $input->getOption('type');
        if (!preg_match('#^[a-zA-Z][a-zA-Z0-9_]*(?:/[a-zA-Z][a-zA-Z0-9_]*)*$#D', $path)) {
            $io->error('Use slash-separated identifiers for the config path, e.g. site/contact_email.');
            return self::INVALID;
        }
        if (!isset(self::TYPES[$type])) {
            $io->error('Choose a config type from ' . implode(', ', array_keys(self::TYPES)) . '.');
            return self::INVALID;
        }
        foreach ($locales as $locale) {
            if (!preg_match('/^[a-zA-Z]+(?:[_-][a-zA-Z0-9]+)*$/D', $locale)) {
                $io->error('Invalid translation locale.');
                return self::INVALID;
            }
        }

        $id = self::SERVICE_PREFIX . str_replace('/', '.', $path);
        if (in_array($id, $this->serviceIds, true)) {
            $io->error("Service '$id' already exists.");
            return self::FAILURE;
        }
        $variable = ConfigPass::getVariableName($id);
        if (in_array($variable, ['', 'this'], true) || isset($this->configs[$variable])) {
            $io->error("Cannot use the autowiring name \$$variable. Choose another path.");
            return self::INVALID;
        }
        foreach ($this->configs as $config) {
            $existing = $config->getPath();
            if (str_starts_with($existing . '/', $path . '/') || str_starts_with($path . '/', $existing . '/')) {
                $io->error("Config path '$path' conflicts with '$existing'.");
                return self::FAILURE;
            }
        }

        $serviceFile = "$this->projectDir/config/packages/$id.yaml";
        if (file_exists($serviceFile) || is_link($serviceFile)) {
            $io->error("Service file already exists: $serviceFile");
            return self::FAILURE;
        }

        $arguments = ['$path' => $path, '$name' => "$id.name", '$description' => "$id.description"];
        $default = $input->getOption('default');
        if ($default !== null) {
            // Escape Symfony's service references and parameter placeholders.
            $default = str_replace('%', '%%', $default);
            $arguments['$defaultValue'] = str_starts_with($default, '@') ? '@' . $default : $default;
        }
        $service = [
            'class' => self::TYPES[$type],
            'autowire' => true,
            'arguments' => $arguments,
            'tags' => ['comfy.config'],
        ];
        $messages = [
            "$id.name" => $input->getOption('name') ?? ucfirst(str_replace('_', ' ', basename($path))),
            "$id.description" => $input->getOption('description'),
        ];

        try {
            $changes = [$serviceFile => [null, Yaml::dump(['services' => [$id => $service]], 5, 2)]];
            foreach ($locales as $locale) {
                $base = "$this->projectDir/translations/messages.$locale";
                if (file_exists("$base.yml") && file_exists("$base.yaml")) {
                    throw new \RuntimeException("Both $base.yml and $base.yaml exist. Use a single catalogue.");
                }
                $file = file_exists("$base.yml") ? "$base.yml" : "$base.yaml";
                $changes[$file] = $this->addMessages($file, $messages);
            }
            $this->writeFiles($changes);
        } catch (\RuntimeException $e) {
            $io->error($e->getMessage());
            return self::FAILURE;
        }

        $io->success("Created $id and updated translations for " . implode(', ', $locales) . '.');
        $io->writeln("Lazy name: \$$variable");

        return self::SUCCESS;
    }

    /** @return array{?string, string} Original and updated file contents. */
    private function addMessages(string $file, array $messages): array
    {
        if (is_link($file) || (file_exists($file) && (!is_file($file) || !is_writable($file)))) {
            throw new \RuntimeException("Cannot update $file.");
        }
        $contents = is_file($file) ? @file_get_contents($file) : null;
        if ($contents === false) {
            throw new \RuntimeException("Cannot read $file.");
        }

        $existing = Yaml::parse($contents ?? '') ?? [];
        if (!is_array($existing)) {
            throw new \RuntimeException("Expected a translation mapping in $file.");
        }
        $this->checkMessageKeys($existing, $messages);

        // Append only, so comments and formatting elsewhere in the catalogue survive.
        $updated = Yaml::dump($messages);
        if ($contents !== null && trim($contents) !== '{}') {
            $updated = $contents . "\n" . $updated;
        }
        if (Yaml::parse($updated) !== $existing + $messages) {
            throw new \RuntimeException("Cannot safely append translations to $file.");
        }

        return [$contents, $updated];
    }

    /** @param array<string, array{?string, string}> $changes */
    private function writeFiles(array $changes): void
    {
        $filesystem = new Filesystem();
        $written = [];
        try {
            foreach ($changes as $file => [$original, $updated]) {
                $filesystem->dumpFile($file, $updated);
                $written[$file] = $original;
            }
        } catch (\RuntimeException $e) {
            foreach ($written as $file => $original) {
                if ($original === null) {
                    $filesystem->remove($file);
                } else {
                    $filesystem->dumpFile($file, $original);
                }
            }
            throw $e;
        }
    }

    private function checkMessageKeys(array $existing, array $messages, string $prefix = ''): void
    {
        foreach ($existing as $key => $value) {
            $id = $prefix . $key;
            if (isset($messages[$id])) {
                throw new \RuntimeException("Translation '$id' already exists.");
            }
            if (is_array($value)) {
                $this->checkMessageKeys($value, $messages, $id . '.');
            }
        }
    }
}
