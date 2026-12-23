<?php

// phpcs:ignoreFile
// Test doubles of the SFTP class of phpseclib 2 and 3, declared only when
// phpseclib is not installed. They record the credentials of the login and
// accept it, so that the cron goes through the upload.

namespace phpseclib\Net {

  if (!class_exists('phpseclib\Net\SFTP')) {

    class SFTP {

      const SOURCE_LOCAL_FILE = 1;

      public static array $logins = [];

      public function __construct(public string $host) {
      }

      public function login($username, $password) {
        static::$logins[] = [$this->host, $username, $password];
        return TRUE;
      }

      public function put($remote_file, $data, $mode = 2) {
        return TRUE;
      }

    }

  }

}

namespace phpseclib3\Net {

  if (!class_exists('phpseclib3\Net\SFTP')) {

    class SFTP extends \phpseclib\Net\SFTP {
    }

  }

}
