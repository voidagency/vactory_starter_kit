<?php

/**
 * @file
 * The function of the mailchimp module, for MailchimpCompatTest.
 */

/**
 * Stands for mailchimp_get_api_object() of mailchimp 3.0.x.
 */
// phpcs:ignore Drupal.NamingConventions.ValidFunctionName.InvalidPrefix
function mailchimp_get_api_object($classname = 'MailchimpApiUser') {
  return (object) ['classname' => $classname];
}
