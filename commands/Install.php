<?php

declare(strict_types=1);

/**
 * Execute blueprint installation workflows from JSON.
 */
class Blueprint_Install_Service
{
	/**
	 * @return array{actions:array<int,string>,warnings:array<int,string>}
	 */
	public function run(array $blueprint, string $destinationPath, bool $skipContent = false, ?array $databaseConfig = null, ?string $installUrl = null): array
	{
		$actions = [];
		$warnings = [];

		if ($destinationPath === '') {
			throw new InvalidArgumentException('Destination path is required.');
		}

		$wpVersion = $this->resolveWordPressVersion($blueprint);
		$coreZipUrl = $this->resolveWordPressZipUrl($wpVersion);

		if (is_file($destinationPath)) {
			throw new RuntimeException(sprintf('Destination exists and is a file: %s', $destinationPath));
		}

		if (!is_dir($destinationPath)) {
			if (!mkdir($destinationPath, 0777, true) && !is_dir($destinationPath)) {
				throw new RuntimeException(sprintf('Could not create destination directory: %s', $destinationPath));
			}

			$actions[] = sprintf('Created destination directory: %s', $destinationPath);
		} elseif ($this->looksLikeWordPressInstallation($destinationPath)) {
			throw new RuntimeException(sprintf('Destination already contains a WordPress installation: %s', $destinationPath));
		} elseif (!$this->isDirectoryEmpty($destinationPath)) {
			throw new RuntimeException(sprintf('Destination directory is not empty: %s', $destinationPath));
		}

		$this->downloadAndExtractZip($coreZipUrl, $destinationPath);
		if ($skipContent) {
			$this->removeDefaultCoreContent($destinationPath);
			$actions[] = 'Skipped default WordPress themes and plugins from core content.';
		}

		if ($databaseConfig !== null) {
			$this->configureAndInstallWordPress($destinationPath, $databaseConfig, $installUrl);
			$actions[] = sprintf('Configured wp-config.php and installed WordPress using DB "%s" at host "%s".', $databaseConfig['db_name'], $databaseConfig['db_host']);
		}

		$actions[] = sprintf('Installed WordPress %s in: %s', $wpVersion, $destinationPath);

		$steps = $blueprint['steps'] ?? [];
		if (!is_array($steps)) {
			throw new RuntimeException('Blueprint "steps" must be an array when provided.');
		}

		foreach ($steps as $index => $step) {
			if (!is_array($step)) {
				$warnings[] = sprintf('Skipping step #%d: step must be an object.', $index + 1);
				continue;
			}

			$stepName = $step['step'] ?? null;
			if (!is_string($stepName) || $stepName === '') {
				$warnings[] = sprintf('Skipping step #%d: missing "step" value.', $index + 1);
				continue;
			}

			if ($stepName === 'installPlugin') {
				try {
					$pluginZipSource = $this->resolveInstallPluginSource($step);
				} catch (InvalidArgumentException $exception) {
					$warnings[] = sprintf('Skipping step #%d (installPlugin): %s', $index + 1, $exception->getMessage());
					continue;
				}

				$pluginsDir = rtrim($destinationPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'plugins';
				$this->installPackageZip($pluginZipSource, $pluginsDir);
				$actions[] = sprintf('Installed plugin from %s', $pluginZipSource);
				continue;
			}

			if ($stepName === 'installTheme') {
				$themeZipSource = $step['themeZipFile'] ?? null;
				if (!is_string($themeZipSource) || $themeZipSource === '') {
					$warnings[] = sprintf('Skipping step #%d (installTheme): missing "themeZipFile".', $index + 1);
					continue;
				}

				$themesDir = rtrim($destinationPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'wp-content' . DIRECTORY_SEPARATOR . 'themes';
				$this->installPackageZip($themeZipSource, $themesDir);
				$actions[] = sprintf('Installed theme from %s', $themeZipSource);
				continue;
			}

			$warnings[] = sprintf('Skipping unsupported step "%s" at index %d.', $stepName, $index + 1);
		}


		return [
			'actions' => $actions,
			'warnings' => $warnings,
		];
	}

	private function isUrl(string $source): bool
	{
		return filter_var($source, FILTER_VALIDATE_URL) !== false;
	}

	/**
	 * @param array<string,mixed> $step
	 */
	private function resolveInstallPluginSource(array $step): string
	{
		$pluginZipFile = $step['pluginZipFile'] ?? null;
		if (is_string($pluginZipFile) && $pluginZipFile !== '') {
			return $pluginZipFile;
		}

		$pluginData = $step['pluginData'] ?? null;
		if (!is_array($pluginData)) {
			throw new InvalidArgumentException('missing "pluginData" or "pluginZipFile".');
		}

		$resource = $pluginData['resource'] ?? null;
		if (!is_string($resource) || $resource === '') {
			throw new InvalidArgumentException('missing "pluginData.resource" value.');
		}

		if ($resource === 'wordpress.org/plugins') {
			$slug = $pluginData['slug'] ?? null;
			if (!is_string($slug) || $slug === '') {
				throw new InvalidArgumentException('"pluginData.slug" is required for resource "wordpress.org/plugins".');
			}

			if (!preg_match('/^[A-Za-z0-9_-]+$/', $slug)) {
				throw new InvalidArgumentException(sprintf('invalid plugin slug "%s".', $slug));
			}

			return sprintf('https://downloads.wordpress.org/plugin/%s.latest-stable.zip', strtolower($slug));
		}

		if ($resource === 'url') {
			$url = $pluginData['url'] ?? null;
			if (!is_string($url) || $url === '') {
				throw new InvalidArgumentException('"pluginData.url" is required for resource "url".');
			}

			if (!$this->isUrl($url)) {
				throw new InvalidArgumentException(sprintf('"pluginData.url" must be a valid URL, got "%s".', $url));
			}

			return $url;
		}

		if ($resource === 'bundled' || $resource === 'bundeled') {
			$path = $pluginData['path'] ?? null;
			if (!is_string($path) || $path === '') {
				throw new InvalidArgumentException('"pluginData.path" is required for resource "bundled"/"bundeled".');
			}

			return $path;
		}

		throw new InvalidArgumentException(sprintf('unsupported "pluginData.resource" value "%s".', $resource));
	}

	/**
	 * @param array<string,mixed> $blueprint
	 */
	private function resolveWordPressVersion(array $blueprint): string
	{
		$preferredVersions = $blueprint['preferredVersions'] ?? [];
		if (!is_array($preferredVersions)) {
			return 'latest';
		}

		$version = $preferredVersions['wp'] ?? 'latest';
		if (!is_string($version) || $version === '') {
			return 'latest';
		}

		return $version;
	}

	private function resolveWordPressZipUrl(string $version): string
	{
		if ($version === 'latest') {
			return 'https://wordpress.org/latest.zip';
		}

		return sprintf('https://wordpress.org/wordpress-%s.zip', $version);
	}

	private function downloadAndExtractZip(string $zipUrl, string $destinationPath): void
	{
		$tempFile = tempnam(sys_get_temp_dir(), 'bp-zip-');
		if ($tempFile === false) {
			throw new RuntimeException('Could not allocate temporary file for WordPress ZIP.');
		}

		try {
			$zipContent = @file_get_contents($zipUrl);
			if ($zipContent === false) {
				throw new RuntimeException(sprintf('Could not download WordPress ZIP: %s', $zipUrl));
			}

			if (@file_put_contents($tempFile, $zipContent) === false) {
				throw new RuntimeException('Could not write downloaded ZIP to a temporary file.');
			}

			$this->extractZipIntoDestination($tempFile, $destinationPath);
		} finally {
			if (is_file($tempFile)) {
				@unlink($tempFile);
			}
		}
	}

	private function removeDefaultCoreContent(string $destinationPath): void
	{
		$wpContentPath = rtrim($destinationPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'wp-content';
		$pluginsPath = $wpContentPath . DIRECTORY_SEPARATOR . 'plugins';
		$themesPath = $wpContentPath . DIRECTORY_SEPARATOR . 'themes';

		$this->removeDirectoryRecursive($pluginsPath);
		$this->removeDirectoryRecursive($themesPath);
	}

	/**
	 * @param array{db_name:string,db_user:string,db_pass:string,db_host:string} $databaseConfig
	 */
	private function configureAndInstallWordPress(string $destinationPath, array $databaseConfig, ?string $installUrl = null): void
	{
		$destinationForWpCli = $this->resolveAbsolutePath($destinationPath);

		$configCommand = sprintf(
			'core config --path=%s --dbname=%s --dbuser=%s --dbpass=%s --dbhost=%s --skip-check',
			escapeshellarg($destinationForWpCli),
			escapeshellarg($databaseConfig['db_name']),
			escapeshellarg($databaseConfig['db_user']),
			escapeshellarg($databaseConfig['db_pass']),
			escapeshellarg($databaseConfig['db_host'])
		);

		$this->runWpCliCommand($configCommand, 'Could not generate wp-config.php.');
		$this->assertWpConfigCreatedInDestination($destinationForWpCli);

		$siteUrl = $installUrl ?? $this->buildSiteUrl($destinationPath);
		$installCommand = sprintf(
			'core install --path=%s --url=%s --title=%s --admin_user=%s --admin_password=%s --admin_email=%s --skip-email',
			escapeshellarg($destinationForWpCli),
			escapeshellarg($siteUrl),
			escapeshellarg('Blueprint Site'),
			escapeshellarg('admin'),
			escapeshellarg('admin'),
			escapeshellarg('admin@example.com')
		);

		$this->runWpCliCommand($installCommand, 'Could not install WordPress after configuring database connection.');
	}

	private function assertWpConfigCreatedInDestination(string $destinationPath): void
	{
		$wpConfigPath = rtrim($destinationPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'wp-config.php';
		if (!is_file($wpConfigPath)) {
			throw new RuntimeException(sprintf('wp-config.php was not created in destination directory: %s', $wpConfigPath));
		}
	}

	private function resolveAbsolutePath(string $path): string
	{
		$resolved = realpath($path);
		if (is_string($resolved) && $resolved !== '') {
			return $resolved;
		}

		if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
			return $path;
		}

		$cwd = getcwd();
		if (!is_string($cwd) || $cwd === '') {
			return $path;
		}

		return $cwd . DIRECTORY_SEPARATOR . $path;
	}

	private function buildSiteUrl(string $destinationPath): string
	{
		$folder = trim(basename($destinationPath), '/');
		if ($folder === '') {
			return 'http://localhost';
		}

		return sprintf('http://localhost/%s', $folder);
	}

	private function runWpCliCommand(string $command, string $errorPrefix): void
	{
		$result = WP_CLI::runcommand($command, [
			'launch' => false,
			'exit_error' => false,
			'return' => 'all',
		]);

		if (!is_object($result) || !property_exists($result, 'return_code') || (int) $result->return_code !== 0) {
			$stderr = is_object($result) && property_exists($result, 'stderr') ? trim((string) $result->stderr) : '';
			$stdout = is_object($result) && property_exists($result, 'stdout') ? trim((string) $result->stdout) : '';
			$details = $stderr !== '' ? $stderr : $stdout;

			if ($details !== '') {
				throw new RuntimeException(sprintf('%s WP-CLI output: %s', $errorPrefix, $details));
			}

			throw new RuntimeException($errorPrefix);
		}
	}

	private function extractZipIntoDestination(string $zipPath, string $destinationPath): void
	{
		$extractDir = $this->createTempDirectory('bp-extract-');

		try {
			$archive = new ZipArchive();
			$openResult = $archive->open($zipPath);
			if ($openResult !== true) {
				throw new RuntimeException(sprintf('Could not open ZIP archive: %s', $zipPath));
			}

			if (!$archive->extractTo($extractDir)) {
				$archive->close();
				throw new RuntimeException(sprintf('Could not extract ZIP archive: %s', $zipPath));
			}

			$archive->close();

			$sourceRoot = $extractDir . DIRECTORY_SEPARATOR . 'wordpress';
			if (!is_dir($sourceRoot)) {
				$sourceRoot = $extractDir;
			}

			$this->copyDirectoryContents($sourceRoot, $destinationPath, false);
		} finally {
			$this->removeDirectoryRecursive($extractDir);
		}
	}

	private function installPackageZip(string $packageSource, string $targetRoot): void
	{
		if (!is_dir($targetRoot) && !mkdir($targetRoot, 0777, true) && !is_dir($targetRoot)) {
			throw new RuntimeException(sprintf('Could not create package target directory: %s', $targetRoot));
		}

		$zipPath = $this->resolvePackageZipPath($packageSource);
		$extractDir = $this->createTempDirectory('bp-package-');

		try {
			$archive = new ZipArchive();
			$openResult = $archive->open($zipPath);
			if ($openResult !== true) {
				throw new RuntimeException(sprintf('Could not open package ZIP: %s', $packageSource));
			}

			if (!$archive->extractTo($extractDir)) {
				$archive->close();
				throw new RuntimeException(sprintf('Could not extract package ZIP: %s', $packageSource));
			}

			$archive->close();

			$packageRoot = $this->findSingleDirectoryOrSelf($extractDir);
			$targetDir = $targetRoot . DIRECTORY_SEPARATOR . basename($packageRoot);

			if (is_dir($targetDir)) {
				throw new RuntimeException(sprintf('Package target already exists: %s', $targetDir));
			}

			if (!mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
				throw new RuntimeException(sprintf('Could not create package target: %s', $targetDir));
			}

			$this->copyDirectoryContents($packageRoot, $targetDir, true);
		} finally {
			$this->removeDirectoryRecursive($extractDir);
			if ($zipPath !== $packageSource && is_file($zipPath)) {
				@unlink($zipPath);
			}
		}
	}

	private function resolvePackageZipPath(string $source): string
	{
		if ($this->isUrl($source)) {
			$tempFile = tempnam(sys_get_temp_dir(), 'bp-pkg-');
			if ($tempFile === false) {
				throw new RuntimeException('Could not allocate temporary file for package ZIP.');
			}

			$content = @file_get_contents($source);
			if ($content === false || @file_put_contents($tempFile, $content) === false) {
				@unlink($tempFile);
				throw new RuntimeException(sprintf('Could not download package ZIP: %s', $source));
			}

			return $tempFile;
		}

		if (!is_file($source)) {
			throw new RuntimeException(sprintf('Package ZIP file does not exist: %s', $source));
		}

		return $source;
	}

	private function createTempDirectory(string $prefix): string
	{
		$tempFile = tempnam(sys_get_temp_dir(), $prefix);
		if ($tempFile === false) {
			throw new RuntimeException('Could not allocate temporary path.');
		}

		@unlink($tempFile);
		if (!mkdir($tempFile, 0777, true) && !is_dir($tempFile)) {
			throw new RuntimeException(sprintf('Could not create temporary directory: %s', $tempFile));
		}

		return $tempFile;
	}

	private function copyDirectoryContents(string $sourceDir, string $targetDir, bool $force): void
	{
		if (!is_dir($sourceDir)) {
			throw new RuntimeException(sprintf('Source directory does not exist: %s', $sourceDir));
		}

		if (!is_dir($targetDir) && !mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
			throw new RuntimeException(sprintf('Could not create target directory: %s', $targetDir));
		}

		$items = scandir($sourceDir);
		if ($items === false) {
			throw new RuntimeException(sprintf('Could not read source directory: %s', $sourceDir));
		}

		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$sourcePath = $sourceDir . DIRECTORY_SEPARATOR . $item;
			$targetPath = $targetDir . DIRECTORY_SEPARATOR . $item;

			if (is_dir($sourcePath)) {
				if (is_dir($targetPath) && !$force) {
					throw new RuntimeException(sprintf('Target directory exists: %s', $targetPath));
				}

				if (is_dir($targetPath) && $force) {
					$this->removeDirectoryRecursive($targetPath);
				}

				if (!mkdir($targetPath, 0777, true) && !is_dir($targetPath)) {
					throw new RuntimeException(sprintf('Could not create target directory: %s', $targetPath));
				}

				$this->copyDirectoryContents($sourcePath, $targetPath, true);
				continue;
			}

			if (file_exists($targetPath) && !$force) {
				throw new RuntimeException(sprintf('Target file exists: %s', $targetPath));
			}

			if (!@copy($sourcePath, $targetPath)) {
				throw new RuntimeException(sprintf('Could not copy file %s to %s', $sourcePath, $targetPath));
			}
		}
	}

	private function findSingleDirectoryOrSelf(string $directory): string
	{
		$items = scandir($directory);
		if ($items === false) {
			return $directory;
		}

		$children = [];
		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$children[] = $item;
		}

		if (count($children) === 1) {
			$single = $directory . DIRECTORY_SEPARATOR . $children[0];
			if (is_dir($single)) {
				return $single;
			}
		}

		return $directory;
	}

	private function isDirectoryEmpty(string $directory): bool
	{
		$items = scandir($directory);
		if ($items === false) {
			return true;
		}

		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			return false;
		}

		return true;
	}

	private function looksLikeWordPressInstallation(string $directory): bool
	{
		$markers = [
			'wp-config.php',
			'wp-load.php',
			'wp-settings.php',
			'wp-admin',
			'wp-includes',
		];

		foreach ($markers as $marker) {
			$path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $marker;
			if (is_file($path) || is_dir($path)) {
				return true;
			}
		}

		return false;
	}

	private function removeDirectoryRecursive(string $directory): void
	{
		if (!is_dir($directory)) {
			return;
		}

		$items = scandir($directory);
		if ($items === false) {
			return;
		}

		foreach ($items as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$path = $directory . DIRECTORY_SEPARATOR . $item;
			if (is_dir($path)) {
				$this->removeDirectoryRecursive($path);
				continue;
			}

			@unlink($path);
		}

		@rmdir($directory);
	}
}

