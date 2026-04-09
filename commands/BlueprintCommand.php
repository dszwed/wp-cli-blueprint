<?php

declare(strict_types=1);

use WP_CLI\Utils;

/**
 * Manage WordPress Playground blueprints.
 */
class Blueprint_Command
{
    private Blueprint_Install_Service $installService;

    public function __construct()
    {
        $this->installService = new Blueprint_Install_Service();
    }

    /**
     * Install WordPress from a blueprint JSON source.
     *
     * ## OPTIONS
     *
     * [<blueprint>]
     * : Path or URL to the blueprint JSON file.
     *
     * [--destination=<path>]
     * : Local directory where WordPress should be downloaded.
      *
      * [--skip-content[=<skip-content>]]
      * : Skip default WordPress themes and plugins from core download. Accepts true/false.
      *
      * [--db-name=<db-name>]
      * : Database name for WordPress installation.
      *
      * [--db-user=<db-user>]
      * : Database user for WordPress installation.
      *
      * [--db-pass=<db-pass>]
      * : Database password for WordPress installation.
      *
      * [--db-host=<db-host>]
      * : Database host for WordPress installation.
      *
      * [--url=<url>]
      * : Site URL used during WordPress installation (with DB options).
     */
    public function install(array $args, array $assocArgs): void
    {
          $this->assertNoUnknownAssocArgs($assocArgs, ['destination', 'skip-content', 'db-name', 'db-user', 'db-pass', 'db-host', 'url']);

        if (count($args) !== 1) {
            WP_CLI::error('Provide exactly one blueprint path or URL as a positional argument.');
        }

        $blueprintSource = (string) $args[0];
        $destination = (string) Utils\get_flag_value($assocArgs, 'destination', getcwd() ?: '.');
        $skipContent = $this->parseBooleanFlag(Utils\get_flag_value($assocArgs, 'skip-content', false), 'skip-content');
        $databaseConfig = $this->parseDatabaseConfig($assocArgs);
        $installUrl = $this->parseInstallUrl($assocArgs);

        if ($blueprintSource === '' || $destination === '') {
            WP_CLI::error('Blueprint source and --destination must be non-empty values.');
        }

        if ($installUrl !== null && $databaseConfig === null) {
            WP_CLI::error('Option --url requires DB options: --db-name, --db-user, --db-pass, --db-host.');
        }

        try {
            $blueprint = $this->loadBlueprint($blueprintSource);
            $result = $this->installService->run($blueprint, $destination, $skipContent, $databaseConfig, $installUrl);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            WP_CLI::error($exception->getMessage());
            return;
        }

        foreach ($result['warnings'] as $warning) {
            WP_CLI::warning($warning);
        }

        foreach ($result['actions'] as $action) {
            WP_CLI::log($action);
        }

        WP_CLI::success('Blueprint install completed.');
    }

    /**
     * Reject unknown options so command behavior remains explicit and stable.
     *
     * @param array<string,mixed> $assocArgs Parsed associative args.
     * @param array<int,string>   $allowed   Allowed option names.
     */
    private function assertNoUnknownAssocArgs(array $assocArgs, array $allowed): void
    {
        $unknown = array_diff(array_keys($assocArgs), $allowed);
        if ($unknown === []) {
            return;
        }

        sort($unknown);

        WP_CLI::error(sprintf('Unknown option(s): %s', implode(', ', array_map(static fn(string $name): string => '--' . $name, $unknown))));
    }

    /**
     * @return array<string,mixed>
     */
    private function loadBlueprint(string $source): array
    {
        if (!$this->isJsonSource($source)) {
            throw new InvalidArgumentException('Blueprint source must point to a .json file path or URL.');
        }

        $json = $this->readSource($source);
        if ($json === '') {
            throw new RuntimeException(sprintf('Blueprint JSON is empty: %s', $source));
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Invalid JSON blueprint: %s', $source));
        }

        return $decoded;
    }

    private function isJsonSource(string $source): bool
    {
        $path = $source;
        if ($this->isUrl($source)) {
            $parsedPath = parse_url($source, PHP_URL_PATH);
            if (!is_string($parsedPath) || $parsedPath === '') {
                return false;
            }

            $path = $parsedPath;
        }

        return str_ends_with(strtolower($path), '.json');
    }

    private function isUrl(string $source): bool
    {
        return filter_var($source, FILTER_VALIDATE_URL) !== false;
    }

    private function readSource(string $source): string
    {
        if ($this->isUrl($source)) {
            $content = @file_get_contents($source);
            if ($content === false) {
                throw new RuntimeException(sprintf('Could not download blueprint JSON from URL: %s', $source));
            }

            return $content;
        }

        if (!is_file($source)) {
            throw new RuntimeException(sprintf('Blueprint file does not exist: %s', $source));
        }

        $content = @file_get_contents($source);
        if ($content === false) {
            throw new RuntimeException(sprintf('Could not read blueprint file: %s', $source));
        }

        return $content;
    }

    /**
     * @param mixed $value
     */
    private function parseBooleanFlag($value, string $flagName): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        throw new InvalidArgumentException(sprintf('Option --%s must be a boolean value.', $flagName));
    }

    /**
     * @param array<string,mixed> $assocArgs
     * @return array{db_name:string,db_user:string,db_pass:string,db_host:string}|null
     */
    private function parseDatabaseConfig(array $assocArgs): ?array
    {
        $dbName = Utils\get_flag_value($assocArgs, 'db-name', null);
        $dbUser = Utils\get_flag_value($assocArgs, 'db-user', null);
        $dbPass = Utils\get_flag_value($assocArgs, 'db-pass', null);
        $dbHost = Utils\get_flag_value($assocArgs, 'db-host', null);

        $provided = [
            'db-name' => $dbName,
            'db-user' => $dbUser,
            'db-pass' => $dbPass,
            'db-host' => $dbHost,
        ];

        $providedCount = 0;
        foreach ($provided as $value) {
            if ($value !== null) {
                $providedCount++;
            }
        }

        if ($providedCount === 0) {
            return null;
        }

        if ($providedCount !== 4) {
            throw new InvalidArgumentException('To auto-install WordPress provide all DB options: --db-name, --db-user, --db-pass, --db-host.');
        }

        foreach ($provided as $flag => $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException(sprintf('Option --%s must be a non-empty string.', $flag));
            }
        }

        return [
            'db_name' => trim((string) $dbName),
            'db_user' => trim((string) $dbUser),
            'db_pass' => (string) $dbPass,
            'db_host' => trim((string) $dbHost),
        ];
    }

    /**
     * @param array<string,mixed> $assocArgs
     */
    private function parseInstallUrl(array $assocArgs): ?string
    {
        $url = Utils\get_flag_value($assocArgs, 'url', null);
        if ($url === null) {
            return null;
        }

        if (!is_string($url) || trim($url) === '') {
            throw new InvalidArgumentException('Option --url must be a non-empty URL.');
        }

        $normalized = trim($url);
        if (filter_var($normalized, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException(sprintf('Option --url is not a valid URL: %s', $normalized));
        }

        return $normalized;
    }
}
