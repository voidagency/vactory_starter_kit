<?php

namespace Drupal\vactory_core;

use Drupal\Core\Site\Settings;

/**
 * Tells whether the hash salt of the site is a value known outside the site.
 *
 * The hash salt ($settings['hash_salt']) signs the one-time login links, the
 * form tokens and other values of the site: it must be a value of its own,
 * kept out of the code. A site started from a project template may have kept
 * the value written in the template.
 *
 * Only SHA-256 fingerprints are listed here, never a salt. A site, or an
 * agency with its own template, adds fingerprints in settings.php:
 *
 * @code
 * $settings['vactory_core_known_hash_salts'] = [hash('sha256', 'the salt')];
 * @endcode
 *
 * Redmine #73457.
 */
final class KnownHashSalts {

  /**
   * Setting with more fingerprints: a list of SHA-256 hexadecimal strings.
   */
  public const SETTING = 'vactory_core_known_hash_salts';

  /**
   * SHA-256 fingerprints of salts known outside a site.
   *
   * Written in a project template, or shared by several sites.
   */
  public const FINGERPRINTS = [
    '7dd209f237abf6d8587ae090f110a17cc3682b866d99fc05cec8b54735021677',
    '3f992009889e82acb72592a13f4f5d6443593f02e2a32552a50c049980d079d1',
    '4bc3cdf8890dcd871d2b3c37fc021f6c1f5abb00ca857a56c1b435fe50313e81',
    'c6673403c84814ca22ed29343d904318374efb0c19450604e34cb822c1b166da',
    '906fa66e1dd3ed97eb7eadf8dde08ef58f6f5ec93029e30b1fefd84b590e7c0e',
  ];

  /**
   * Whether the hash salt of the site is a known one.
   */
  public static function siteSaltIsKnown(): bool {
    $salt = Settings::get('hash_salt');
    return is_string($salt) && self::isKnown($salt, (array) Settings::get(self::SETTING, []));
  }

  /**
   * Whether a salt matches a listed fingerprint.
   *
   * @param string $salt
   *   The salt.
   * @param array $more_fingerprints
   *   Fingerprints added to the list of the profile.
   */
  public static function isKnown(string $salt, array $more_fingerprints = []): bool {
    if ($salt === '') {
      return FALSE;
    }
    $fingerprint = hash('sha256', $salt);
    foreach ([...self::FINGERPRINTS, ...array_values($more_fingerprints)] as $known) {
      if (is_string($known) && hash_equals(strtolower($known), $fingerprint)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
