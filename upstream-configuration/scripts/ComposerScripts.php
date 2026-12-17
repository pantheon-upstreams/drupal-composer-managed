<?php

namespace DrupalComposerManaged;

use Composer\Package\Link;
use Composer\Script\Event;
use Composer\Semver\VersionParser;

/**
 * Implementation for Composer scripts and Composer hooks.
 */
class ComposerScripts {

  /**
   * Prepare for Composer to update dependencies.
   */
  public static function preUpdate(Event $event) {
    // Apply updates to top-level composer.json
    static::applyComposerJsonUpdates($event);
  }

  /**
   * postUpdate.
   *
   * After "composer update" runs, we have the opportunity to do additional
   * fixups to the project files.
   *
   * @param Composer\Script\Event $event
   *   The Event object passed in from Composer
   */
  public static function postUpdate(Event $event) {
    // for future use
  }

  /**
   * Set a root requirement in the loaded package, so this run resolves it too.
   */
  private static function setRootRequire(Event $event, $package, $constraint) {
    $rootPackage = $event->getComposer()->getPackage();
    $requires = $rootPackage->getRequires();
    $requires[$package] = new Link(
      $rootPackage->getName(),
      $package,
      (new VersionParser())->parseConstraints($constraint),
      Link::TYPE_REQUIRE,
      $constraint
    );
    $rootPackage->setRequires($requires);
  }

  /**
   * Apply composer.json Updates.
   *
   * During the Composer pre-update hook, check to see if there are any
   * updates that need to be made to the composer.json file. We cannot simply
   * change the composer.json file in the upstream, because doing so would
   * result in many merge conflicts.
   */
  public static function applyComposerJsonUpdates(Event $event) {
    $io = $event->getIO();

    $composerJsonContents = file_get_contents("composer.json");
    $composerJson = json_decode($composerJsonContents, TRUE);
    $originalComposerJson = $composerJson;

    // Check to see if the platform PHP version (which should be major.minor.patch)
    // is the same as the Pantheon PHP version (which is only major.minor).
    // If they do not match, force an update to the platform PHP version. If they
    // have the same major.minor version, then
    $platformPhpVersion = static::getCurrentPlatformPhp($event);
    $pantheonPhpVersion = static::getPantheonPhpVersion($event);
    $updatedPlatformPhpVersion = static::bestPhpPatchVersion($pantheonPhpVersion);
    if (!empty($updatedPlatformPhpVersion) && (empty($platformPhpVersion) || (substr($platformPhpVersion, 0, strlen($pantheonPhpVersion)) != $pantheonPhpVersion))) {
      $io->write("<info>Setting platform.php from '$platformPhpVersion' to '$updatedPlatformPhpVersion' to conform to pantheon php version.</info>");
      $composerJson['config']['platform']['php'] = $updatedPlatformPhpVersion;
    }

    // composer/installers 2.4.0 fixes GHSA-cq4x-wmwc-7frq; 1.x is blocked by Composer's advisory check.
    if (isset($composerJson['require']['composer/installers']) && preg_match('/^\^?1\./', $composerJson['require']['composer/installers'])) {
      $io->write("<info>Updating composer/installers to ^2.4</info>");
      $composerJson['require']['composer/installers'] = '^2.4';
      static::setRootRequire($event, 'composer/installers', '^2.4');
    }

    // add our post-update-cmd hook if it's not already present
    $our_hook = 'DrupalComposerManaged\\ComposerScripts::postUpdate';
    // if does not exist, add as an empty arry
    if (!isset($composerJson['scripts']['post-update-cmd'])) {
      $composerJson['scripts']['post-update-cmd'] = [];
    }

    // if exists and is a string, convert to a single-item array (n.b. do not actually need the if exists check because we just assured that it does)
    if (is_string($composerJson['scripts']['post-update-cmd'])) {
      $composerJson['scripts']['post-update-cmd'] = [$composerJson['scripts']['post-update-cmd']];
    }

    // if exists and is an array and does not contain our hook, add our hook (again, only the last check is needed)
    if (!in_array($our_hook, $composerJson['scripts']['post-update-cmd'])) {
      $io->write("<info>Adding post-update-cmd hook to composer.json</info>");
      $composerJson['scripts']['post-update-cmd'][] = $our_hook;

      // We're making our other changes if and only if we're already adding our hook
      // so that we don't overwrite customer's changes if they undo these changes.
      // We don't want customers to remove our hook, so it will be re-added if they remove it.

      // Remove our upstream convenience scripts, if the user has not removed them.
      if (isset($composerJson['scripts']['upstream-require'])) {
        unset($composerJson['scripts']['upstream-require']);
      }

      // Also remove it from the scripts-descriptions section.
      if (isset($composerJson['scripts-descriptions']['upstream-require'])) {
        unset($composerJson['scripts-descriptions']['upstream-require']);
      }

      // This may have been the last item in the scripts-descriptions section, so remove it.
      if (isset($composerJson['scripts-descriptions']) && empty($composerJson['scripts-descriptions'])) {
        unset($composerJson['scripts-descriptions']);
      }

      // enable patching if it isn't already enabled
      if (!isset($composerJson['extra']['enable-patching'])) {
        $io->write("<info>Setting enable-patching to true</info>");
        $composerJson['extra']['enable-patching'] = TRUE;
      }

      // allow phpstan/extension-installer in preparation for Drupal 10
      if (!isset($composerJson['config']['allow-plugins']['phpstan/extension-installer'])) {
        $io->write("<info>Allow phpstan/extension-installer in preparation for Drupal 10</info>");
        $composerJson['config']['allow-plugins']['phpstan/extension-installer'] = TRUE;
      }

      // allow php-http/discovery
      if (!isset($composerJson['config']['allow-plugins']['php-http/discovery'])) {
        $io->write("<info>Allow php-http/discovery</info>");
        $composerJson['config']['allow-plugins']['php-http/discovery'] = TRUE;
      }

      // allow tbachert/spi
      if (!isset($composerJson['config']['allow-plugins']['tbachert/spi'])) {
        $io->write("<info>Allow tbachert/spi</info>");
        $composerJson['config']['allow-plugins']['tbachert/spi'] = TRUE;
      }
    }

    // Ignore everything in the 'recipes' directory, if it isn't already ignored.
    if (!file_exists('recipes/.gitignore')) {
      $io->write("<info>Adding .gitignore to recipes directory</info>");
      mkdir('recipes');
      file_put_contents('recipes/.gitignore', '*' . PHP_EOL . '!/.gitignore' . PHP_EOL);
    }

    if (serialize($composerJson) == serialize($originalComposerJson)) {
      return;
    }

    // Write the updated composer.json file
    $composerJsonContents = static::jsonEncodePretty($composerJson);
    file_put_contents("composer.json", $composerJsonContents . PHP_EOL);
  }

  /**
   * jsonEncodePretty.
   *
   * Convert a nested array into a pretty-printed json-encoded string.
   *
   * @param array $data
   *   The data array to encode
   *
   * @return string
   *   The pretty-printed encoded string version of the supplied data.
   */
  public static function jsonEncodePretty(array $data) {
    $prettyContents = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $prettyContents = preg_replace('#": \[\s*("[^"]*")\s*\]#m', '": [\1]', $prettyContents);

    return $prettyContents;
  }

  /**
   * Get current platform.php value.
   */
  private static function getCurrentPlatformPhp(Event $event) {
    $composer = $event->getComposer();
    $config = $composer->getConfig();
    $platform = $config->get('platform') ?: [];
    if (isset($platform['php'])) {
      return $platform['php'];
    }
    return NULL;
  }

  /**
   * Get the PHP version from pantheon.yml or pantheon.upstream.yml file.
   */
  private static function getPantheonConfigPhpVersion($path) {
    if (!file_exists($path)) {
      return NULL;
    }
    if (preg_match('/^php_version:\s?(\d+\.\d+)$/m', file_get_contents($path), $matches)) {
      return $matches[1];
    }
  }

  /**
   * Get the PHP version from pantheon.yml.
   */
  private static function getPantheonPhpVersion(Event $event) {
    $composer = $event->getComposer();
    $config = $composer->getConfig();
    $pantheonYmlPath = dirname($config->get('vendor-dir')) . '/pantheon.yml';
    $pantheonUpstreamYmlPath = dirname($config->get('vendor-dir')) . '/pantheon.upstream.yml';

    if ($pantheonYmlVersion = static::getPantheonConfigPhpVersion($pantheonYmlPath)) {
      return $pantheonYmlVersion;
    }
    elseif ($upstreamYmlVersion = static::getPantheonConfigPhpVersion($pantheonUpstreamYmlPath)) {
      return $upstreamYmlVersion;
    }
    return NULL;
  }

  /**
   * Determine which patch version to use when the user changes their platform php version.
   */
  private static function bestPhpPatchVersion($pantheonPhpVersion) {
    // Drupal 12 requires PHP 8.5 at a minimum.
    // Drupal 11 requires PHP 8.3 at a minimum.
    // Drupal 10 requires PHP 8.1 at a minimum.
    // Drupal 9 requires PHP 7.3 at a minimum.
    // Integrated Composer requires PHP 7.1 at a minimum.
    $patchVersions = [
      '8.5' => '8.5.14',
      '8.4' => '8.4.29',
      '8.3' => '8.3.38',
      '8.2' => '8.2.37',
      '8.1' => '8.1.31',
    // EOL final patch version below this line.
      '8.0' => '8.0.30',
      '7.4' => '7.4.33',
      '7.3' => '7.3.33',
      '7.2' => '7.2.34',
      '7.1' => '7.1.33',
    ];
    if (isset($patchVersions[$pantheonPhpVersion])) {
      return $patchVersions[$pantheonPhpVersion];
    }
    // This feature is disabled if the user selects an unsupported php version.
    return '';
  }

}
