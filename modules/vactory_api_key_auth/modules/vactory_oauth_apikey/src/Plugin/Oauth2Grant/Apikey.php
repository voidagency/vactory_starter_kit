<?php

namespace Drupal\vactory_oauth_apikey\Plugin\Oauth2Grant;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Plugin\Oauth2GrantBase;
use Drupal\vactory_oauth_apikey\OAuth2\Server\Grant\ApikeyGrant;
use League\OAuth2\Server\Grant\GrantTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Api Key custom grant type plugin.
 *
 * @Oauth2Grant(
 *   id = "apikey",
 *   label = @Translation("Api Key Grant")
 * )
 */
class Apikey extends Oauth2GrantBase implements ContainerFactoryPluginInterface {

  /**
   * User repository service.
   *
   * @var \League\OAuth2\Server\Repositories\UserRepositoryInterface
   */
  protected $userRepository;

  /**
   * Refresh token repository service.
   *
   * @var \League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface
   */
  protected $refreshTokenRepository;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * User auth service.
   *
   * @var \Drupal\user\UserAuthInterface
   */
  protected $userAuth;

  /**
   * Entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = new static($configuration, $plugin_id, $plugin_definition);
    $instance->userRepository = $container->get('simple_oauth_password_grant.repositories.user');
    $instance->refreshTokenRepository = $container->get('simple_oauth.repositories.refresh_token');
    $instance->configFactory = $container->get('config.factory');
    $instance->userAuth = $container->get('user.auth');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function getGrantType(Consumer $client): GrantTypeInterface {
    $grant = new ApikeyGrant(
      $this->userRepository,
      $this->refreshTokenRepository,
      $this->userAuth,
      $this->entityTypeManager
    );
    // Refresh token lifetime of the client, as simple_oauth 6 grants do.
    $refresh_ttl = $client->get('refresh_token_expiration')->isEmpty() ? 1209600 : (int) $client->get('refresh_token_expiration')->value;
    $grant->setRefreshTokenTTL(new \DateInterval(sprintf('PT%dS', $refresh_ttl)));
    return $grant;
  }

}
