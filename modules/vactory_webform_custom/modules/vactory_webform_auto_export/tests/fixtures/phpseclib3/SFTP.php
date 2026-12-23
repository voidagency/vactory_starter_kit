<?php

namespace phpseclib3\Net;

// The class name of phpseclib.
// phpcs:disable Drupal.NamingConventions.ValidClassName.NoUpperAcronyms

/**
 * Test double of phpseclib 3 SFTP, for SFTPControllerTest.
 *
 * Loaded only when phpseclib 3 is not installed. Records its calls; the
 * password "secret" logs in.
 */
class SFTP {

  /**
   * Same value as in phpseclib 3.
   */
  const SOURCE_LOCAL_FILE = 1;

  /**
   * Calls received.
   *
   * @var array
   */
  public static array $calls = [];

  /**
   * Connects to the host.
   */
  public function __construct(public string $host) {
    static::$calls[] = ['connect', $host];
  }

  /**
   * Logs in.
   */
  public function login($username, $password) {
    static::$calls[] = ['login', $username];
    return $password === 'secret';
  }

  /**
   * Puts a file.
   */
  public function put($remote_file, $data, $mode = 2) {
    static::$calls[] = ['put', $remote_file, $data, $mode];
    return TRUE;
  }

}
