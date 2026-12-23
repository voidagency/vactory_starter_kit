<?php

namespace Drupal\Tests\vactory_job_ads\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\SchemaCheckTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_job_ads\Form\JobApplicationConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The configure route of vactory_job_ads exists and serves its settings form.
 *
 * "drush en vactory_job_ads" installs the module, then builds the link of the
 * "configure" route of its .info.yml: the route did not exist and the command
 * failed (Redmine #72211).
 *
 * The settings are saved with the strict schema check of kernel tests: they
 * had no schema and every save failed (Redmine #72852).
 *
 * @group vactory_job_ads
 */
#[RunTestsInSeparateProcesses]
class JobAdsConfigureRouteTest extends KernelTestBase {

  use SchemaCheckTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'vactory_job_ads'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: its config schema is only discovered
    // when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->container->get('router.builder')->rebuild();
    // The settings shipped by the module, without the rest of its config
    // (content type, webforms, views) and its dependencies.
    $path = $this->container->get('extension.list.module')->getPath('vactory_job_ads');
    $storage = new FileStorage($path . '/config/install');
    $this->config('vactory_job_ads.admin_settings')
      ->setData($storage->read('vactory_job_ads.admin_settings'))
      ->save();
  }

  /**
   * Builds the configure link of the module, as "drush en" does.
   */
  public function testConfigureLink(): void {
    $info = $this->container->get('extension.list.module')->getExtensionInfo('vactory_job_ads');
    $this->assertSame('vactory_job_ads.admin_settings', $info['configure']);
    $url = Url::fromRoute($info['configure']);
    $this->assertSame('/admin/config/system/vactory-job-ads', $url->toString());

    $route = $this->container->get('router.route_provider')->getRouteByName($info['configure']);
    $this->assertSame('\\' . JobApplicationConfig::class, $route->getDefault('_form'));

    $admin = $this->createUser(['administer site configuration']);
    $this->assertTrue($url->access($admin));
    $editor = $this->createUser(['access content']);
    $this->assertFalse($url->access($editor));
  }

  /**
   * The form shows and saves the candidate mode read by the module.
   */
  public function testSettingsForm(): void {
    $form_builder = $this->container->get('form_builder');
    $form = $form_builder->getForm(JobApplicationConfig::class);
    $this->assertEquals(VACTORY_JOB_ADS_CANDIDATE_VIA_FORM, $form['vactory_job_ads_candidate_mode']['#default_value']);

    $form_state = (new FormState())->setValues([
      'vactory_job_ads_candidate_mode' => (string) VACTORY_JOB_ADS_CANDIDATE_VIA_EMAIL,
    ]);
    $form_builder->submitForm(JobApplicationConfig::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertEquals(VACTORY_JOB_ADS_CANDIDATE_VIA_EMAIL, $this->config('vactory_job_ads.admin_settings')->get('vactory_job_ads_candidate_mode'));
  }

  /**
   * The form shows the saved candidate mode, not a settings.php override.
   *
   * The form declared another config as editable: it read the candidate mode
   * with the overrides, and a submit saved the overridden value (Redmine
   * #72852).
   */
  public function testSettingsFormIgnoresOverrides(): void {
    $GLOBALS['config']['vactory_job_ads.admin_settings']['vactory_job_ads_candidate_mode'] = (string) VACTORY_JOB_ADS_CANDIDATE_VIA_USER_SPACE;
    $this->container->get('config.factory')->reset();
    // The module reads the overridden value.
    $this->assertEquals(VACTORY_JOB_ADS_CANDIDATE_VIA_USER_SPACE, \Drupal::config('vactory_job_ads.admin_settings')->get('vactory_job_ads_candidate_mode'));

    try {
      $form = $this->container->get('form_builder')->getForm(JobApplicationConfig::class);
      $this->assertEquals(VACTORY_JOB_ADS_CANDIDATE_VIA_FORM, $form['vactory_job_ads_candidate_mode']['#default_value']);
    }
    finally {
      unset($GLOBALS['config']['vactory_job_ads.admin_settings']);
    }
  }

  /**
   * The shipped settings, and those saved by the form, match their schema.
   */
  public function testSettingsSchema(): void {
    $this->assertConfigSchemaByName('vactory_job_ads.admin_settings');

    $form_state = (new FormState())->setValues([
      'vactory_job_ads_candidate_mode' => (string) VACTORY_JOB_ADS_CANDIDATE_VIA_USER_SPACE,
    ]);
    $this->container->get('form_builder')->submitForm(JobApplicationConfig::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertConfigSchemaByName('vactory_job_ads.admin_settings');
    $this->assertSame((string) VACTORY_JOB_ADS_CANDIDATE_VIA_USER_SPACE, $this->config('vactory_job_ads.admin_settings')->get('vactory_job_ads_candidate_mode'));
  }

}
