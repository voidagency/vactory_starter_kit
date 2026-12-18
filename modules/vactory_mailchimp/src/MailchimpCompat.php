<?php

namespace Drupal\vactory_mailchimp;

/**
 * Mailchimp module calls that work from mailchimp 2.x to mailchimp 4.0.
 *
 * Mailchimp 3.1 deprecates mailchimp_get_api_object() and 4.0 removes it;
 * its replacement, the mailchimp.api service, does not exist in mailchimp
 * 3.0.x nor before 2.2.9, which the profile still accepts. The method calls
 * the service when the mailchimp module has it and the old function
 * otherwise, so the result is the one of the mailchimp module on disk
 * (Redmine #72851). Delete the fallback once the profile requires
 * mailchimp 2.2.9 or 3.1.
 */
final class MailchimpCompat {

  /**
   * Instantiates a Mailchimp library object.
   *
   * @param string $classname
   *   A \Mailchimp\MailchimpApiUser class name, e.g. MailchimpLists.
   *
   * @return \Mailchimp\MailchimpApiUser|null
   *   The Mailchimp library object, NULL without Mailchimp access.
   */
  public static function getApiObject(string $classname) {
    if (\Drupal::hasService('mailchimp.api')) {
      return \Drupal::service('mailchimp.api')->getApiObject($classname);
    }
    return mailchimp_get_api_object($classname);
  }

}
