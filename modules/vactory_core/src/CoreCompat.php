<?php

namespace Drupal\vactory_core;

use Drupal\Core\Extension\Exception\UnknownExtensionException;
use Drupal\text\TextSummary;
use Drupal\user\OneTimeAuthentication;
use Drupal\user\UserInterface;

/**
 * Core API calls that work from Drupal 10.3 to Drupal 13.
 *
 * Core 11.4 deprecates user_pass_rehash(), user_cancel_url(), text_summary()
 * and system_region_list(), and removes them from Drupal 13; their
 * replacements do not exist before 11.4. Each method calls the replacement
 * when core has it and the old function otherwise, so the result is the one
 * of the core on disk (Redmine #72292). Delete the fallbacks once the profile
 * requires Drupal 11.4.
 */
final class CoreCompat {

  /**
   * Hash of a one-time login or cancel link, as core computes it.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account.
   * @param int|string $timestamp
   *   The timestamp of the link.
   *
   * @return string
   *   The hash.
   */
  public static function userPassRehash(UserInterface $account, $timestamp): string {
    if (\Drupal::hasService(OneTimeAuthentication::class)) {
      return \Drupal::service(OneTimeAuthentication::class)->generateHmac($account, $timestamp);
    }
    return user_pass_rehash($account, $timestamp);
  }

  /**
   * Absolute URL of the account cancellation confirmation.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account to cancel.
   * @param array $options
   *   Options; 'langcode' sets the language of the URL.
   *
   * @return string
   *   The URL.
   */
  public static function userCancelUrl(UserInterface $account, array $options = []): string {
    if (\Drupal::hasService(OneTimeAuthentication::class)) {
      return \Drupal::service(OneTimeAuthentication::class)->generateCancelConfirmUrl($account, $options)->toString();
    }
    return user_cancel_url($account, $options);
  }

  /**
   * Summary of a text, cut at the delimiter or at a size.
   *
   * @param string $text
   *   The text.
   * @param string|null $format
   *   The text format.
   * @param int|string|null $size
   *   The size of the summary; the default summary length if NULL.
   *
   * @return string
   *   The summary.
   */
  public static function textSummary(string $text, $format = NULL, $size = NULL): string {
    if (!\Drupal::hasService(TextSummary::class)) {
      return text_summary($text, $format, $size);
    }
    $size ??= \Drupal::config('text.settings')->get('default_summary_length');
    return \Drupal::service(TextSummary::class)->generate($text, $format, (int) $size);
  }

  /**
   * Visible regions of a theme.
   *
   * @param string $theme
   *   The theme name.
   *
   * @return array
   *   Region labels keyed by machine name; empty if the theme is unknown.
   */
  public static function visibleRegions(string $theme): array {
    try {
      $extension = \Drupal::service('theme_handler')->getTheme($theme);
    }
    catch (UnknownExtensionException) {
      return [];
    }
    if (method_exists($extension, 'listVisibleRegions')) {
      return $extension->listVisibleRegions();
    }
    return system_region_list($theme, REGIONS_VISIBLE);
  }

}
