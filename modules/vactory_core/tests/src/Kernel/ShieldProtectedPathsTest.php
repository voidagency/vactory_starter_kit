<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\path_alias\AliasRepositoryInterface;
use Drupal\path_alias\Entity\PathAlias;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shield, "only protect the listed paths": match on the normalized path.
 *
 * Patch of the profile on drupal/shield (Redmine #73390). Drupal decodes the
 * requested path and resolves routes and aliases without regard to case; the
 * listed paths are compared with the path in that form. Requests go through
 * the HTTP kernel of the site, middleware of Shield included.
 *
 * Unchanged, and tested here: paths that are not listed, and the mode
 * "protect everything but the listed paths", which keeps the literal
 * comparison.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class ShieldProtectedPathsTest extends KernelTestBase {

  /**
   * Values of shield.settings:method.
   */
  private const EXCLUDE = 0;
  private const INCLUDE = 1;

  /**
   * What Shield did with a request.
   */
  private const ASKED = 'credentials asked';
  private const SKIPPED = 'skipped (path)';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'language',
    'path_alias',
    'shield',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // SQLite compares ASCII letters only without regard to case. The databases
    // of the sites (MySQL, MariaDB) also hold letters with and without accent
    // as equal: this repository answers like them.
    $container->register('vactory_core_test.loose_alias_repository', LooseCollationAliasRepository::class)
      ->setDecoratedService('path_alias.repository')
      ->addArgument(new Reference('vactory_core_test.loose_alias_repository.inner'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'language', 'user', 'shield']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => '', 'fr' => 'fr'])
      ->save();
    $this->config('shield.settings')
      ->set('shield_enable', TRUE)
      // Tests run with the CLI, which Shield lets through by default.
      ->set('allow_cli', FALSE)
      ->set('credential_provider', 'shield')
      ->set('credentials.shield.user', 'shield-user')
      ->set('credentials.shield.pass', 'shield-pass')
      ->save();
    PathAlias::create(['path' => '/user/password', 'alias' => '/reset'])->save();
    $this->assertInstanceOf(AliasRepositoryInterface::class, $this->container->get('path_alias.repository'));
  }

  /**
   * Listed paths are protected, however the path is written.
   */
  #[DataProvider('providerListedPaths')]
  public function testListedPathAsksCredentials(string $paths, string $requested): void {
    $this->setPaths($paths, self::INCLUDE);
    $this->assertSame(self::ASKED, $this->shieldAnswer($requested), $requested);
  }

  /**
   * Paths written as listed, then the forms Drupal resolves to them.
   */
  public static function providerListedPaths(): array {
    $cases = [];
    $spellings = [
      "/user/login" => [
        // As listed: protected before the patch as well.
        '/user/login',
        '/user/login/',
        '/fr/user/login',
        // Other forms of the same path.
        '/User/Login',
        '/USER/LOGIN',
        '/fr/User/Login',
        '/%75ser/login',
        '/%75%73%65%72/%6C%6F%67%69%6E',
        '/fr/%75ser/login',
        '/%66r/user/login',
        '/%55ser/Login',
        '/u%C5%BFer/login',
        '/fr/u%C5%BFer/login',
        '/user%2Flogin',
        '/user%2flogin',
        '/fr%2Fuser%2Flogin',
        '/user/login%2F',
        '/user//login',
        '/user%2F%2Flogin',
        '/%2Fuser/login',
        '/user/login%2f/',
      ],
      "/user/*" => [
        '/user/login',
        '/User/login',
        '/%75ser/password',
        '/u%C5%BFer/1/edit',
        '/user%2Flogin',
        // Bytes that are not UTF-8, and a line break.
        '/User/%FF',
        '/user/a%0Ab',
      ],
      "/reset" => [
        // The alias and its system path: protected before the patch as well.
        '/reset',
        '/user/password',
        '/fr/reset',
        // Other forms of the alias and of its system path.
        '/Reset',
        '/%72eset',
        '/re%C5%BFet',
        '/r%C3%A9set',
        '/User/Password',
        '/user%2Fpassword',
        '/u%C5%BFer/password',
      ],
      "/user/password" => [
        '/user/password',
        '/reset',
        '/RESET',
        '/r%C3%A9set',
        '/%72eset/',
      ],
      "/a b" => [
        '/a%20b',
        '/a+b',
        '/A%20B',
      ],
      "<front>" => [
        '/',
        '/fr',
        '/fr/',
        '/%66r',
      ],
    ];
    foreach ($spellings as $paths => $requests) {
      foreach ($requests as $requested) {
        $cases["$paths <- $requested"] = [$paths, $requested];
      }
    }
    return $cases;
  }

  /**
   * Paths that are not listed stay open, as before.
   */
  #[DataProvider('providerUnlistedPaths')]
  public function testUnlistedPathStaysOpen(string $paths, string $requested): void {
    $this->setPaths($paths, self::INCLUDE);
    $this->assertSame(self::SKIPPED, $this->shieldAnswer($requested), $requested);
  }

  /**
   * Paths that no listed path names.
   */
  public static function providerUnlistedPaths(): array {
    $cases = [];
    $spellings = [
      "/user/login" => [
        '/',
        '/fr',
        '/user',
        '/user/password',
        '/User/Password',
        '/reset',
        '/user/login/extra',
        '/user/loginx',
        '/xuser/login',
        '/fr/user/password',
        '/%75ser/password',
        '/de/user/login',
        '/node/1',
      ],
      "/user/*" => [
        '/user',
        '/users/login',
        '/fr',
      ],
      "/reset" => [
        '/user/login',
        '/reset/now',
        '/resets',
      ],
      // Nothing listed: nothing is protected.
      "" => [
        '/user/login',
        '/User/Login',
        '/',
      ],
    ];
    foreach ($spellings as $paths => $requests) {
      foreach ($requests as $requested) {
        $cases["$paths <- $requested"] = [$paths, $requested];
      }
    }
    return $cases;
  }

  /**
   * The mode "protect everything but the listed paths" compares as before.
   *
   * Only a path written as listed (or its alias, or its system path) is let
   * through; any other form asks for the credentials.
   */
  #[DataProvider('providerExcludeMode')]
  public function testExcludeModeIsUnchanged(string $paths, string $requested, string $expected): void {
    $this->setPaths($paths, self::EXCLUDE);
    $this->assertSame($expected, $this->shieldAnswer($requested), $requested);
  }

  /**
   * Answers of the exclude mode, the same with and without the patch.
   */
  public static function providerExcludeMode(): array {
    $cases = [];
    $answers = [
      "/user/login" => [
        '/user/login' => self::SKIPPED,
        '/user/login/' => self::SKIPPED,
        '/fr/user/login' => self::SKIPPED,
        '/User/Login' => self::ASKED,
        '/%75ser/login' => self::ASKED,
        '/u%C5%BFer/login' => self::ASKED,
        '/user%2Flogin' => self::ASKED,
        '/user//login' => self::ASKED,
        '/user/password' => self::ASKED,
        '/' => self::ASKED,
      ],
      "/user/*" => [
        '/user/login' => self::SKIPPED,
        '/User/login' => self::ASKED,
        '/user' => self::ASKED,
      ],
      "/reset" => [
        '/reset' => self::SKIPPED,
        '/user/password' => self::SKIPPED,
        '/user/login' => self::ASKED,
      ],
      "" => [
        '/user/login' => self::ASKED,
        '/' => self::ASKED,
      ],
    ];
    foreach ($answers as $paths => $requests) {
      foreach ($requests as $requested => $expected) {
        $cases["$paths <- $requested"] = [$paths, $requested, $expected];
      }
    }
    return $cases;
  }

  /**
   * The credentials of Shield open a listed path, in any form.
   */
  public function testCredentialsOpenListedPath(): void {
    $this->setPaths("/user/login", self::INCLUDE);
    // On MySQL and MariaDB the route is also found for letters their collation
    // holds as equal ("ſ" for "s"); SQLite, used here, does not resolve them.
    foreach (['/user/login', '/User/Login', '/%75ser/login', '/user%2Flogin'] as $requested) {
      $request = Request::create($requested);
      $request->server->set('PHP_AUTH_USER', 'shield-user');
      $request->server->set('PHP_AUTH_PW', 'shield-pass');
      $response = $this->container->get('http_kernel')->handle($request);
      // Drupal serves the same page for each of these forms.
      $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), $requested);
      $this->assertStringContainsString('user-login-form', (string) $response->getContent(), $requested);
      $this->assertSame('authenticated', $request->headers->get('X-Shield-Status'), $requested);
    }
  }

  /**
   * Sets the listed paths and the mode.
   */
  private function setPaths(string $paths, int $method): void {
    $this->config('shield.settings')
      ->set('paths', $paths)
      ->set('method', $method)
      ->save();
  }

  /**
   * Sends a request without credentials through the HTTP kernel of the site.
   *
   * @return string
   *   self::ASKED when Shield answered 401 and asked for the credentials,
   *   else the status Shield wrote on the request it let through.
   */
  private function shieldAnswer(string $requested): string {
    $request = Request::create($requested);
    $response = $this->container->get('http_kernel')->handle($request);
    if ($response->getStatusCode() === Response::HTTP_UNAUTHORIZED && $response->headers->has('WWW-Authenticate')) {
      $this->assertFalse($request->headers->has('X-Shield-Status'), $requested);
      return self::ASKED;
    }
    return (string) $request->headers->get('X-Shield-Status');
  }

}
