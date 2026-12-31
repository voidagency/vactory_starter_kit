<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Site\Settings;
use Drupal\Core\Session\AccountInterface;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\media\Entity\Media;
use Drupal\media\Entity\MediaType;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\simple_oauth\Functional\SimpleOauthTestTrait;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Live mode routes of EditLiveMode, through the HTTP kernel.
 *
 * Routes vactory_decoupled.edit_live_mode_image (POST
 * /api/edit_live_mode_image) and vactory_decoupled.edit_live_mode (POST
 * /api/edit_live_mode). The requests go through the HTTP kernel, with a
 * session cookie: routing, access check of the route, controller. The image
 * goes to public://live-mode-images, becomes an image media, and the media is
 * set on the dynamic field of the target block or paragraph (Redmine #73379).
 * Both routes are deprecated since 3.4.2 (Redmine #73623): each call raises a
 * deprecation and logs a warning, with the same answer.
 *
 * @group vactory_decoupled
 * @group legacy
 */
#[RunTestsInSeparateProcesses]
class EditLiveModeHttpTest extends KernelTestBase {

  use MediaTypeCreationTrait;
  use SimpleOauthTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'dblog',
  ];

  /**
   * {@inheritdoc}
   *
   * Config installed with vactory_decoupled whose keys have no schema.
   */
  protected static $configSchemaCheckerExclusions = [
    // Listed in vactory_core/tests/fixtures/shipped-config-missing-schema.txt
    // (Redmine #71770).
    'core.entity_form_display.block_content.vactory_banner.default',
    'core.entity_form_display.paragraph.vactory_component.default',
    'core.entity_form_display.paragraph.vactory_paragraph_block.default',
    'core.entity_form_display.paragraph.vactory_paragraph_multi_template.default',
    'core.entity_form_display.paragraph.views_reference.default',
    'core.entity_view_display.media.audio.default',
    'core.entity_view_display.media.video.default',
    'field.field.block_content.vactory_block_component.field_dynamic_block_components',
    'field.field.paragraph.vactory_component.field_vactory_component',
    'field.field.paragraph.vactory_paragraph_tab.field_tab_templates',
    'vactory_decoupled_breadcrumb.settings',
    'vactory_dynamic_field.settings',
    // Open Graph tags: their schema comes with metatag_open_graph, not
    // installed here.
    'metatag.metatag_defaults.node',
  ];

  /**
   * Deprecation raised by each call of a route, for a route name.
   */
  const DEPRECATION = 'The "%s" route of the "Edit live" mode is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.4.3. Remove the "Edit live" mode from the front (@vactorynext/core 3.4.0). See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md';

  /**
   * Password of the test accounts, generated for each test.
   */
  protected string $password;

  /**
   * Secret of the OAuth clients, generated for each test.
   */
  protected string $clientSecret;

  /**
   * The block whose dynamic field receives the image.
   */
  protected BlockContent $block;

  /**
   * An account with the "edit content live mode" permission.
   */
  protected AccountInterface $editor;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The memory cache of kernel tests serializes what it stores: the JSON:API
    // resource types of jsonapi_extras hold services. Not cached here.
    if ($container->hasDefinition('cache.jsonapi_resource_types')) {
      $container->register('cache.jsonapi_resource_types', NullBackend::class)
        ->addArgument('jsonapi_resource_types');
    }
    $container->getDefinition('file_system')
      ->setClass(UploadedFileTestFileSystem::class);
  }

  /**
   * Public files in a real folder.
   *
   * The uploads of the tests are files of the system temporary folder. PHP's
   * rename() cannot move them into the virtual file system (vfs://) that
   * kernel tests use for public files, whatever moves them: Symfony's
   * UploadedFile::move() in the controller of 3.4.1, or
   * UploadedFileTestFileSystem::moveUploadedFile() for the upload handler of
   * core.
   */
  protected string $publicDirectory;

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->publicDirectory = sys_get_temp_dir() . '/vactory-live-mode-' . $this->databasePrefix;
    mkdir($this->publicDirectory, 0775, TRUE);
    $settings = Settings::getAll();
    $settings['file_public_path'] = $this->publicDirectory;
    new Settings($settings);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->publicDirectory);
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->password = bin2hex(random_bytes(16));
    $this->clientSecret = bin2hex(random_bytes(16));
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    if (version_compare(\Drupal::VERSION, '11.1', '<')) {
      // Same install as JsonapiSettingsInstallTest, which needs Drupal 11.1+.
      $this->markTestSkipped('Drupal 11.1+ only: grouped module install.');
    }
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user']);
    $this->installSchema('user', ['users_data']);
    $this->container->get('module_installer')->install([
      'decoupled_router',
      'simple_oauth',
      'simple_oauth_password_grant',
      'vactory_api_key_auth',
      'media',
      // Declared by vactory_paragraphs (Redmine #72292), listed before it as
      // a site install does.
      'viewsreference',
      'vactory_paragraphs',
      'social_auth',
      'vactory_decoupled_breadcrumb',
      'user_registrationpassword',
      'ultimate_cron',
      'vactory_dynamic_field_dummy',
      // Needed by the JSON:API resources of vactory_decoupled; installed by
      // the profile in a site install.
      'captcha',
      'editor',
      'file_entity',
      'shortcut',
    ]);
    $this->container->get('module_installer')->install(['jsonapi', 'jsonapi_extras', 'vactory_decoupled']);
    if (!MediaType::load('image')) {
      $this->createMediaType('image', ['id' => 'image']);
    }

    // The anonymous account, as on a site.
    $this->createUser([], NULL, FALSE, ['uid' => 0, 'name' => '', 'status' => 0]);
    // Uid 1 would have every permission.
    $this->createUser();
    $this->editor = $this->createUser(['edit content live mode']);

    $this->block = BlockContent::create([
      'type' => 'vactory_block_component',
      'info' => 'Live mode block',
      'field_dynamic_block_components' => [
        'widget_id' => 'vactory_dynamic_field_dummy:test',
        'widget_data' => json_encode([
          '0' => ['image' => ['old' => ['selection' => [['target_id' => 999]]]]],
        ]),
      ],
    ]);
    $this->block->save();
  }

  /**
   * An editor uploads an image: media created, set on the block.
   *
   * Characterization: same result before and after the core upload handler.
   */
  public function testEditorUploadsImage(): void {
    $response = $this->upload($this->editor, $this->pngFile('photo.png'));
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $this->assertSame(['message' => 'Block updated !'], json_decode($response->getContent(), TRUE));

    $media = $this->lastMedia();
    $this->assertSame('image', $media->bundle());
    $this->assertSame('photo.png', $media->label());
    $this->assertTrue($media->isPublished());
    $file = File::load($media->get('field_media_image')->target_id);
    $this->assertSame('public://live-mode-images/photo.png', $file->getFileUri());
    $this->assertFileExists($file->getFileUri());
    $this->assertTrue($file->isPermanent());

    $block = BlockContent::load($this->block->id());
    $data = json_decode($block->get('field_dynamic_block_components')->widget_data, TRUE);
    $selection = reset($data[0]['image']);
    $this->assertSame([['target_id' => (int) $media->id()]], array_map(
      fn($item) => ['target_id' => (int) $item['target_id']],
      $selection['selection'],
    ));
  }

  /**
   * An editor uploads an image for a paragraph: new revisions point to it.
   *
   * Characterization: same result before and after the core upload handler.
   */
  public function testEditorUploadsImageOnParagraph(): void {
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => 'vactory_dynamic_field_dummy:test',
        'widget_data' => json_encode([
          '0' => ['image' => ['old' => ['selection' => [['target_id' => 999]]]]],
        ]),
      ],
    ]);
    $paragraph->save();
    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Live mode page',
      'field_vactory_paragraphs' => [$paragraph],
    ]);
    $node->save();
    $node_revision = $node->getRevisionId();

    $response = $this->upload($this->editor, $this->pngFile('paragraph.png'), [
      'id' => '0.image',
      'paragraphId' => $paragraph->id(),
      'nid' => $node->id(),
    ]);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $this->assertSame([
      'status' => TRUE,
      'message' => 'Image updated !',
    ], json_decode($response->getContent(), TRUE));

    $media = $this->lastMedia();
    $paragraph = Paragraph::load($paragraph->id());
    $data = json_decode($paragraph->get('field_vactory_component')->widget_data, TRUE);
    $selection = reset($data[0]['image']);
    $this->assertSame((int) $media->id(), (int) $selection['selection'][0]['target_id']);
    $node = Node::load($node->id());
    $this->assertNotEquals($node_revision, $node->getRevisionId());
    $this->assertEquals($paragraph->getRevisionId(), $node->get('field_vactory_paragraphs')->target_revision_id);
  }

  /**
   * The front sends the image with a Bearer token, as the front does.
   *
   * The token of a client that has the role of the editor as scope uploads;
   * the token of a client without that scope gets a 403, for the same editor.
   */
  public function testBearerToken(): void {
    $this->setUpOauth();
    Role::create(['id' => 'live_editor', 'label' => 'Live editor'])
      ->grantPermission('edit content live mode')->save();
    $editor = $this->createUser([], NULL, FALSE, ['pass' => $this->password, 'roles' => ['live_editor']]);
    $role_scope = $this->createScope('live_editor', Oauth2ScopeInterface::GRANULARITY_ROLE, 'live_editor');
    $other_scope = $this->createScope('content_reader', Oauth2ScopeInterface::GRANULARITY_PERMISSION, 'access content');

    $token = $this->passwordToken($this->createClient('front_role', $role_scope), $editor);
    $response = $this->upload(NULL, $this->pngFile('bearer.png'), NULL, $token);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $file = File::load($this->lastMedia()->get('field_media_image')->target_id);
    $this->assertSame('public://live-mode-images/bearer.png', $file->getFileUri());
    $this->assertSame((int) $editor->id(), (int) $file->getOwnerId());

    $token = $this->passwordToken($this->createClient('front_other', $other_scope), $editor);
    $response = $this->upload(NULL, $this->pngFile('bearer-refused.png'), NULL, $token);
    $this->assertSame(403, $response->getStatusCode(), $response->getContent());
    $this->assertFileDoesNotExist('public://live-mode-images/bearer-refused.png');
  }

  /**
   * Targets that do not exist: 400, and no file nor media is created.
   */
  public static function providerInvalidTargets(): array {
    return [
      'block field' => [['id' => 'BLOCK|missing.key'], 'Cannot find concerned field'],
      'block' => [['id' => 'block:999999|0.image'], 'Cannot find target block !'],
      'paragraph' => [['id' => '0.image', 'paragraphId' => '999999', 'nid' => '999999'], 'Cannot get target paragraph'],
      'no paragraph id' => [['id' => '0.image'], 'Cannot get target paragraph'],
      'no id' => [[], 'Missing target id'],
    ];
  }

  /**
   * An image for a target that does not exist leaves nothing behind.
   */
  #[DataProvider('providerInvalidTargets')]
  public function testInvalidTargetCreatesNothing(array $parameters, string $message): void {
    if (isset($parameters['id'])) {
      $parameters['id'] = str_replace('BLOCK', 'block:' . $this->block->id(), $parameters['id']);
    }
    $response = $this->upload($this->editor, $this->pngFile('orphan.png'), $parameters);
    $this->assertSame(400, $response->getStatusCode(), $response->getContent());
    $this->assertSame(['message' => $message], json_decode($response->getContent(), TRUE));
    $this->assertNull($this->lastMedia());
    $this->assertSame([], File::loadMultiple());
    $this->assertFileDoesNotExist('public://live-mode-images/orphan.png');
  }

  /**
   * Text edit of a paragraph field that does not exist: 400, nothing saved.
   *
   * The error was returned under "status" instead of "code": the route
   * answered 200 "Field updated !" without changing anything.
   */
  public function testEditRouteUnknownParagraphField(): void {
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => 'vactory_dynamic_field_dummy:test',
        'widget_data' => json_encode(['0' => ['title' => 'Title']]),
      ],
    ]);
    $paragraph->save();
    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Live mode page',
      'field_vactory_paragraphs' => [$paragraph],
    ]);
    $node->save();
    $revision = $paragraph->getRevisionId();

    $body = json_encode([
      'id' => '0.missing',
      'content' => 'Text',
      'paragraphId' => $paragraph->id(),
      'nid' => $node->id(),
    ]);
    $request = Request::create('/api/edit_live_mode', 'POST', [], [], [], [], $body);
    $response = $this->send($request, $this->editor);
    $this->assertSame(400, $response->getStatusCode(), $response->getContent());
    $this->assertSame(['message' => 'Cannot find concerned field'], json_decode($response->getContent(), TRUE));
    $this->assertEquals($revision, Paragraph::load($paragraph->id())->getRevisionId());
  }

  /**
   * An editor edits a text of a paragraph: 200, new revisions saved.
   *
   * Characterization of the text edit route before its deprecation
   * (Redmine #73623): same answer and same writes afterwards.
   */
  public function testEditRouteUpdatesParagraphField(): void {
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => 'vactory_dynamic_field_dummy:test',
        'widget_data' => json_encode(['0' => ['title' => 'Title']]),
      ],
    ]);
    $paragraph->save();
    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Live mode page',
      'field_vactory_paragraphs' => [$paragraph],
    ]);
    $node->save();
    $node_revision = $node->getRevisionId();

    $body = json_encode([
      'id' => '0.title',
      'content' => 'New title',
      'paragraphId' => $paragraph->id(),
      'nid' => $node->id(),
    ]);
    $request = Request::create('/api/edit_live_mode', 'POST', [], [], [], [], $body);
    $response = $this->send($request, $this->editor);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $this->assertSame([
      'status' => TRUE,
      'message' => 'Field updated !',
    ], json_decode($response->getContent(), TRUE));

    $paragraph = Paragraph::load($paragraph->id());
    $data = json_decode($paragraph->get('field_vactory_component')->widget_data, TRUE);
    $this->assertSame('New title', $data[0]['title']);
    $node = Node::load($node->id());
    $this->assertNotEquals($node_revision, $node->getRevisionId());
    $this->assertEquals($paragraph->getRevisionId(), $node->get('field_vactory_paragraphs')->target_revision_id);
  }

  /**
   * The text edit route signals its deprecation; same answer and writes.
   */
  public function testEditRouteIsDeprecated(): void {
    $this->expectDeprecation(sprintf(self::DEPRECATION, 'vactory_decoupled.edit_live_mode'));
    $this->testEditRouteUpdatesParagraphField();
    $this->assertSame(['vactory_decoupled.edit_live_mode (/api/edit_live_mode)'], $this->deprecationLogs());
  }

  /**
   * The image route signals its deprecation; same answer and writes.
   */
  public function testImageRouteIsDeprecated(): void {
    $this->expectDeprecation(sprintf(self::DEPRECATION, 'vactory_decoupled.edit_live_mode_image'));
    $this->testEditorUploadsImage();
    $this->assertSame(['vactory_decoupled.edit_live_mode_image (/api/edit_live_mode_image)'], $this->deprecationLogs());
  }

  /**
   * A call refused by the access check of the route does not log.
   */
  public function testRefusedCallIsNotLogged(): void {
    $response = $this->send($this->editRequest(), NULL);
    $this->assertSame(403, $response->getStatusCode(), $response->getContent());
    $this->assertSame([], $this->deprecationLogs());
  }

  /**
   * An editor uploads an image for a template of a multiple paragraph.
   */
  public function testEditorUploadsImageOnMultipleParagraph(): void {
    $target = $this->createMultipleParagraph();
    $response = $this->upload($this->editor, $this->pngFile('tab.png'), $target);
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $tab = Paragraph::load($target['paragraphTabId']);
    $data = json_decode($tab->get('field_tab_templates')->getValue()[0]['widget_data'], TRUE);
    $selection = reset($data[0]['image']);
    $this->assertSame((int) $this->lastMedia()->id(), (int) $selection['selection'][0]['target_id']);
  }

  /**
   * Template deltas that are not a template of the tab.
   */
  public static function providerInvalidTemplateDeltas(): array {
    return [
      'negative' => ['-1'],
      'not numeric' => ['first'],
      'out of bounds' => ['5'],
    ];
  }

  /**
   * An invalid template delta: 400, and no file nor media is created.
   */
  #[DataProvider('providerInvalidTemplateDeltas')]
  public function testInvalidTemplateDeltaCreatesNothing(string $delta): void {
    $target = ['templateDelta' => $delta] + $this->createMultipleParagraph();
    $response = $this->upload($this->editor, $this->pngFile('delta.png'), $target);
    $this->assertSame(400, $response->getStatusCode(), $response->getContent());
    $this->assertSame(['message' => 'Invalid template delta'], json_decode($response->getContent(), TRUE));
    $this->assertNull($this->lastMedia());
    $this->assertSame([], File::loadMultiple());
  }

  /**
   * Text edit of a template that does not exist: 400, nothing saved.
   */
  public function testEditRouteInvalidTemplateDelta(): void {
    $target = ['templateDelta' => '5'] + $this->createMultipleParagraph();
    $revision = Paragraph::load($target['paragraphTabId'])->getRevisionId();
    $body = json_encode(['id' => '0.title', 'content' => 'Text'] + $target);
    $request = Request::create('/api/edit_live_mode', 'POST', [], [], [], [], $body);
    $response = $this->send($request, $this->editor);
    $this->assertSame(400, $response->getStatusCode(), $response->getContent());
    $this->assertSame(['message' => 'Cannot find concerned field'], json_decode($response->getContent(), TRUE));
    $this->assertEquals($revision, Paragraph::load($target['paragraphTabId'])->getRevisionId());
  }

  /**
   * The file belongs to the account that uploads it.
   */
  public function testFileOwnerIsTheUploader(): void {
    $this->upload($this->editor, $this->pngFile('owner.png'));
    $file = File::load($this->lastMedia()->get('field_media_image')->target_id);
    $this->assertSame((int) $this->editor->id(), (int) $file->getOwnerId());
  }

  /**
   * Accounts without the permission.
   *
   * One request per test: after a first 403 page, a second request of the
   * same test kernel gets a 405.
   */
  public static function providerAccountsWithoutPermission(): array {
    return [
      'anonymous' => [FALSE],
      'authenticated' => [TRUE],
    ];
  }

  /**
   * Without the permission, the image route refuses: 403, nothing written.
   */
  #[DataProvider('providerAccountsWithoutPermission')]
  public function testImageRouteNeedsThePermission(bool $authenticated): void {
    $account = $authenticated ? $this->createUser(['access content']) : NULL;
    $response = $this->upload($account, $this->pngFile('refused.png'));
    $this->assertSame(403, $response->getStatusCode(), $response->getContent());
    $this->assertNull($this->lastMedia());
    $this->assertFileDoesNotExist('public://live-mode-images/refused.png');
  }

  /**
   * Without the permission, the text edit route refuses: 403.
   */
  #[DataProvider('providerAccountsWithoutPermission')]
  public function testEditRouteNeedsThePermission(bool $authenticated): void {
    $account = $authenticated ? $this->createUser(['access content']) : NULL;
    $response = $this->send($this->editRequest(), $account);
    $this->assertSame(403, $response->getStatusCode(), $response->getContent());
  }

  /**
   * With the permission, the text edit request reaches the controller.
   *
   * Characterization: an unknown translation key, same answer as before.
   */
  public function testEditRouteWithThePermission(): void {
    $response = $this->send($this->editRequest(), $this->editor);
    $this->assertSame(400, $response->getStatusCode(), $response->getContent());
    $this->assertSame(['message' => 'Cannot get key: missing.key'], json_decode($response->getContent(), TRUE));
  }

  /**
   * A name with a second extension is renamed by core.
   */
  public function testDoubleExtensionIsRenamed(): void {
    $response = $this->upload($this->editor, $this->pngFile('x.php.png'));
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $file = File::load($this->lastMedia()->get('field_media_image')->target_id);
    $this->assertSame('public://live-mode-images/x.php_.png', $file->getFileUri());
    $this->assertFileDoesNotExist('public://live-mode-images/x.php.png');
  }

  /**
   * Files that are not png, gif, jpg, jpeg or webp images are refused.
   */
  public function testNonImagesAreRefused(): void {
    $files = [
      'drawing.svg' => '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>',
      'page.html' => '<html><body>Page</body></html>',
      'text.png' => 'Plain text, not an image.',
    ];
    foreach ($files as $name => $content) {
      $response = $this->upload($this->editor, $this->file($name, $content));
      $this->assertSame(400, $response->getStatusCode(), $name . ': ' . $response->getContent());
      $this->assertFileDoesNotExist('public://live-mode-images/' . $name);
    }
    $this->assertNull($this->lastMedia());
    $this->assertSame([], File::loadMultiple());
  }

  /**
   * A second upload with the same name gets its own file.
   */
  public function testSameNameIsNotOverwritten(): void {
    $this->upload($this->editor, $this->pngFile('same.png', 10));
    $first = File::load($this->lastMedia()->get('field_media_image')->target_id);
    $first_size = filesize($first->getFileUri());

    $response = $this->upload($this->editor, $this->pngFile('same.png', 20));
    $this->assertSame(200, $response->getStatusCode(), $response->getContent());
    $second = File::load($this->lastMedia()->get('field_media_image')->target_id);

    $this->assertNotSame($first->getFileUri(), $second->getFileUri());
    $this->assertSame('public://live-mode-images/same_0.png', $second->getFileUri());
    $this->assertSame('public://live-mode-images/same.png', $first->getFileUri());
    $this->assertSame($first_size, filesize($first->getFileUri()));
  }

  /**
   * Sends an upload to the image route.
   */
  protected function upload(?AccountInterface $account, UploadedFile $file, ?array $parameters = NULL, ?string $token = NULL): Response {
    $parameters ??= ['id' => 'block:' . $this->block->id() . '|0.image'];
    $request = Request::create('/api/edit_live_mode_image', 'POST', $parameters, [], ['file' => $file]);
    if ($token) {
      $request->headers->set('Authorization', 'Bearer ' . $token);
    }
    return $this->send($request, $account);
  }

  /**
   * Sends a request through the HTTP kernel, logged in by session cookie.
   */
  protected function send(Request $request, ?AccountInterface $account): Response {
    $session = $this->container->get('request_stack')->getCurrentRequest()->getSession();
    $session->set('uid', $account?->id());
    $request->setSession($session);
    if ($account) {
      $name = $this->container->get('session_configuration')->getOptions($request)['name'];
      $request->cookies->set($name, 'test-session');
    }
    $kernel = $this->container->get('http_kernel');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
  }

  /**
   * Keys of simple_oauth, as on a site.
   */
  protected function setUpOauth(): void {
    mkdir($this->siteDirectory . '/keys', 0775);
    foreach (['public' => $this->publicKey, 'private' => $this->privateKey] as $name => $key) {
      $path = "{$this->siteDirectory}/keys/$name.key";
      file_put_contents($path, $key);
      chmod($path, 0660);
      $this->config('simple_oauth.settings')->set($name . '_key', $path)->save();
    }
    // No captcha on the login route in the test.
    $this->config('vactory_decoupled.settings')->set('routes', '')->save();
  }

  /**
   * A scope open to the password grant.
   */
  protected function createScope(string $name, string $granularity, string $value): Oauth2Scope {
    $scope = Oauth2Scope::create([
      'name' => $name,
      'description' => $name,
      'grant_types' => [
        'password' => ['status' => TRUE],
        'refresh_token' => ['status' => TRUE],
      ],
      'granularity_id' => $granularity,
      'granularity_configuration' => [$granularity => $value],
    ]);
    $scope->save();
    return $scope;
  }

  /**
   * A client of the front with one default scope.
   */
  protected function createClient(string $client_id, Oauth2Scope $scope): Consumer {
    // Long expiry: the request time of a kernel test is the time it started.
    $client = Consumer::create([
      'label' => $client_id,
      'client_id' => $client_id,
      'secret' => $this->clientSecret,
      'grant_types' => ['password', 'refresh_token'],
      'scopes' => [['scope_id' => $scope->id()]],
      'access_token_expiration' => 86400,
    ]);
    $client->save();
    return $client;
  }

  /**
   * Requests a password token without scope, as the front does.
   */
  protected function passwordToken(Consumer $client, AccountInterface $account): string {
    $request = Request::create('/oauth/token', 'POST', [
      'grant_type' => 'password',
      'client_id' => $client->get('client_id')->value,
      'client_secret' => $this->clientSecret,
      'username' => $account->getAccountName(),
      'password' => $this->password,
    ]);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE)['access_token'];
  }

  /**
   * A text edit request for an unknown translation key.
   */
  protected function editRequest(): Request {
    $body = json_encode(['type' => 'i18n', 'id' => 'missing.key', 'content' => 'Text']);
    return Request::create('/api/edit_live_mode', 'POST', [], [], [], [], $body);
  }

  /**
   * A page with a multiple paragraph of one tab with one template.
   *
   * @return array
   *   The parameters of an image for that template.
   */
  protected function createMultipleParagraph(): array {
    $tab = Paragraph::create([
      'type' => 'vactory_paragraph_tab',
      'field_tab_templates' => [
        'widget_id' => 'vactory_dynamic_field_dummy:test',
        'widget_data' => json_encode([
          '0' => [
            'title' => 'Title',
            'image' => ['old' => ['selection' => [['target_id' => 999]]]],
          ],
        ]),
      ],
    ]);
    $main = Paragraph::create([
      'type' => 'vactory_paragraph_multi_template',
      'field_vactory_paragraph_tab' => [$tab],
    ]);
    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Live mode page',
      'field_vactory_paragraphs' => [$main],
    ]);
    $node->save();
    return [
      'id' => '0.image',
      'nid' => $node->id(),
      'paragraphId' => $main->id(),
      'paragraphTabId' => $tab->id(),
      'templateDelta' => '0',
    ];
  }

  /**
   * Route and path of the deprecation warnings in the vactory_decoupled log.
   *
   * @return string[]
   *   One "route (path)" per warning.
   */
  protected function deprecationLogs(): array {
    $rows = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables', 'severity'])
      ->condition('type', 'vactory_decoupled')
      ->orderBy('wid')
      ->execute()->fetchAll();
    $logs = [];
    foreach ($rows as $row) {
      if (str_starts_with($row->message, 'Deprecated "Edit live" mode route called')) {
        $this->assertEquals(RfcLogLevel::WARNING, $row->severity);
        $variables = unserialize($row->variables, ['allowed_classes' => FALSE]);
        $logs[] = $variables['%route'] . ' (' . $variables['%path'] . ')';
      }
    }
    return $logs;
  }

  /**
   * The last media created, if any.
   */
  protected function lastMedia(): ?Media {
    $ids = $this->container->get('entity_type.manager')->getStorage('media')
      ->getQuery()->accessCheck(FALSE)->sort('mid', 'DESC')->range(0, 1)->execute();
    return $ids ? Media::load(reset($ids)) : NULL;
  }

  /**
   * A PNG image of the given width, as a test upload.
   */
  protected function pngFile(string $name, int $width = 4): UploadedFile {
    $image = imagecreatetruecolor($width, 4);
    ob_start();
    imagepng($image);
    return $this->file($name, ob_get_clean());
  }

  /**
   * A file with the given content, as a test upload.
   */
  protected function file(string $name, string $content): UploadedFile {
    $path = tempnam(sys_get_temp_dir(), 'live-mode-');
    file_put_contents($path, $content);
    return new UploadedFile($path, $name, NULL, UPLOAD_ERR_OK, TRUE);
  }

}
