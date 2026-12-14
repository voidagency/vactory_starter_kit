<?php

/**
 * @file
 * Post update functions for vactory_user.
 */

/**
 * Lets users log in with their e-mail address or username (email_registration).
 */
function vactory_user_post_update_login_with_email_or_username() {
  $module_handler = \Drupal::moduleHandler();
  if (!$module_handler->moduleExists('email_registration')) {
    $message = t('email_registration is not installed: nothing to do.');
  }
  elseif ($module_handler->moduleExists('email_registration_username')) {
    $message = t('email_registration_username is installed: login_with_username left as is.');
  }
  elseif (_vactory_user_enable_login_with_username()) {
    $message = t('email_registration.settings:login_with_username set to TRUE: login with the e-mail address or the username.');
  }
  else {
    $message = t('email_registration.settings:login_with_username is already TRUE: nothing to do.');
  }
  return $message;
}
