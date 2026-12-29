<?php

declare(strict_types=1);

namespace Drupal\vactory_decoupled\Resource;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi_resources\Resource\EntityResourceBase;
use Drupal\user\UserInterface;
use Drupal\vactory_core\CoreCompat;
use Drupal\vactory_decoupled\OneTimeCodeFlood;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Password update resource of jsonapi_user_resources.
 *
 * Replaces \Drupal\jsonapi_user_resources\Resource\PasswordUpdate on the
 * jsonapi_user_resources.password_update route. The password is changed with
 * a one-time login code (timestamp, hash), as before, with these differences:
 * - an account that has no password is refused, with the answer given to a
 *   code that is not valid: such an account logs in another way (identity
 *   provider), or gets its first password from an administrator;
 * - "timestamp" must be a number, "hash" and "pass" non-empty strings (422);
 * - failed attempts are limited by account, and by trusted visitor address
 *   when the site sets it (429 over the limit, even with a valid code), and
 *   logged (see OneTimeCodeFlood).
 *
 * Redmine #73457.
 *
 * @see \Drupal\vactory_decoupled\Routing\UserResourcesRouteSubscriber
 */
final class UserPasswordUpdate extends EntityResourceBase implements ContainerInjectionInterface {

  /**
   * Answer to a code that is not accepted.
   */
  private const REFUSED = 'The password reset information is no longer valid.';

  /**
   * Constructs the resource.
   */
  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    private readonly OneTimeCodeFlood $flood,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new self(
      $container->get('config.factory'),
      $container->get('datetime.time'),
      OneTimeCodeFlood::create($container, 'vactory_decoupled.password_update', 'Password update', 'password_update')
    );
  }

  /**
   * Handles the resource request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel $document
   *   The document.
   * @param \Drupal\user\UserInterface $user
   *   The account.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   The response.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When a value is missing or malformed, or the code is not accepted.
   * @throws \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException
   *   When too many attempts failed.
   */
  public function process(Request $request, JsonApiDocumentTopLevel $document, UserInterface $user): ResourceResponse {
    $uid = (string) $user->id();
    $wait = $this->flood->blockedFor($uid);
    if ($wait !== NULL) {
      throw new TooManyRequestsHttpException($wait, 'Too many failed attempts. Try again later.');
    }
    $values = $this->values($document);
    $refusal = $this->refusal($user, $values['timestamp'], $values['hash']);
    if ($refusal !== NULL) {
      $this->flood->registerFailure($uid, $refusal);
      throw new UnprocessableEntityHttpException(self::REFUSED);
    }
    $this->flood->clear($uid);
    $settings = $this->configFactory->get('user.settings');
    $user->setPassword($values['pass']);
    // As jsonapi_user_resources: a new account is activated when the site
    // verifies e-mails.
    if ($user->isBlocked() && !$user->getLastAccessedTime() && $settings->get('verify_mail')) {
      $user->activate();
    }
    $user->save();
    return $this->createJsonapiResponse($this->createIndividualDataFromEntity($user), $request);
  }

  /**
   * Reads timestamp, hash and pass from the document.
   *
   * @return array
   *   The timestamp (int), the hash and the password (non-empty strings).
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When one is missing or malformed.
   */
  private function values(JsonApiDocumentTopLevel $document): array {
    $data = $document->getData();
    if ($data->getCardinality() !== 1) {
      throw new UnprocessableEntityHttpException("The request document's primary data must not be an array.");
    }
    $resource_object = $data->getIterator()->current();
    assert($resource_object instanceof ResourceObject);
    $values = [];
    foreach (['timestamp', 'hash', 'pass'] as $property) {
      if (!$resource_object->hasField($property)) {
        throw new UnprocessableEntityHttpException(sprintf('Missing required property "%s".', $property));
      }
      $values[$property] = $resource_object->getField($property);
    }
    $timestamp = $values['timestamp'];
    if (!is_int($timestamp) && !(is_string($timestamp) && ctype_digit($timestamp))) {
      throw new UnprocessableEntityHttpException('The property "timestamp" must be a number.');
    }
    foreach (['hash', 'pass'] as $property) {
      if (!is_string($values[$property]) || $values[$property] === '') {
        throw new UnprocessableEntityHttpException(sprintf('The property "%s" must be a non-empty string.', $property));
      }
    }
    $values['timestamp'] = (int) $timestamp;
    return $values;
  }

  /**
   * Why the one-time login code does not change the password, NULL if it does.
   *
   * Same rule as core's one-time login link, and never for an account that
   * has no password.
   *
   * @return string|null
   *   The reason of the refusal, for the log (never the code), or NULL.
   */
  private function refusal(UserInterface $user, int $timestamp, string $hash): ?string {
    if ((string) $user->getPassword() === '') {
      return 'the account has no password';
    }
    $timeout = (int) $this->configFactory->get('user.settings')->get('password_reset_timeout');
    $current = $this->time->getRequestTime();
    $accepted = $timestamp <= $current
      && $current - $timestamp < $timeout
      && $timestamp >= $user->getLastLoginTime()
      && hash_equals(CoreCompat::userPassRehash($user, $timestamp), $hash);
    return $accepted ? NULL : 'code refused';
  }

}
