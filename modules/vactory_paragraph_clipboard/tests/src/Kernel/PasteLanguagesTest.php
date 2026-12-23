<?php

namespace Drupal\Tests\vactory_paragraph_clipboard\Kernel;

use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Languages of a paragraph pasted into a page (Redmine #73135).
 *
 * A pasted paragraph kept every translation of its source, also those of
 * languages that the page does not have: once the page is translated into
 * such a language, it showed the text of the page the paragraph was copied
 * from. The paste goes through its route, as the button of the back office
 * sends it.
 *
 * @group vactory_paragraph_clipboard
 */
#[RunTestsInSeparateProcesses]
class PasteLanguagesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'text',
    'filter',
    'node',
    'language',
    'entity_reference_revisions',
    'paragraphs',
    'vactory_paragraph_clipboard',
    'vactory_paragraph_clipboard_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('paragraph');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'language']);
    $this->container->get('node.grant_storage')->writeDefault();
    ConfigurableLanguage::createFromLangcode('fr')->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    ParagraphsType::create(['id' => 'text', 'label' => 'Text'])->save();
    ParagraphsType::create(['id' => 'tabs', 'label' => 'Tabs'])->save();
    foreach (['text', 'tabs'] as $bundle) {
      $this->createField('paragraph', $bundle, 'field_title', 'string', TRUE);
    }
    $this->createField('paragraph', 'tabs', 'field_tab', 'entity_reference_revisions', FALSE);
    $this->createField('node', 'page', 'field_vactory_paragraphs', 'entity_reference_revisions', FALSE);

    // The first account is the super user: not used.
    $this->createUser();
    $this->setCurrentUser($this->createUser([
      'access content',
      'edit paragraph content',
      'edit any page content',
    ]));
  }

  /**
   * A language that the page does not have is not pasted.
   */
  public function testLanguageMissingFromThePageIsNotPasted(): void {
    $source = $this->createParagraph('Defense', 'Défense');
    $this->createPage('Defense', [$source], 'Défense');
    $page = $this->createPage('Space', []);

    $pasted = $this->paste($source, $page);
    $this->assertSame(['en'], array_keys($pasted->getTranslationLanguages()));
    $this->assertSame('Defense', $pasted->get('field_title')->value);

    // The page is translated later: the paragraph has no French text.
    $page = $this->reload($page);
    $page->addTranslation('fr', ['title' => 'Espace'])->save();
    $paragraph = $this->reload($page)->getTranslation('fr')->get('field_vactory_paragraphs')->entity;
    $this->assertFalse($paragraph->hasTranslation('fr'), 'The French text of the source page is not shown.');
  }

  /**
   * Characterization: a language that the page has is pasted, as before.
   */
  public function testLanguageOfThePageIsPasted(): void {
    $source = $this->createParagraph('Defense', 'Défense');
    $page = $this->createPage('Space', [], 'Espace');

    $pasted = $this->paste($source, $page);
    $this->assertSame(['en', 'fr'], array_keys($pasted->getTranslationLanguages()));
    $this->assertSame('Défense', $pasted->getTranslation('fr')->get('field_title')->value);
  }

  /**
   * The paragraphs inside a pasted paragraph follow the same rule.
   */
  public function testNestedParagraphsFollowTheSameRule(): void {
    $tab = $this->createParagraph('First tab', 'Premier onglet');
    $source = $this->createParagraph('Tabs', 'Onglets', 'tabs', ['field_tab' => [$tab]]);
    $page = $this->createPage('Space', []);

    $pasted = $this->paste($source, $page);
    $pasted_tab = $pasted->get('field_tab')->entity;
    $this->assertNotSame($tab->id(), $pasted_tab->id());
    $this->assertSame(['en'], array_keys($pasted->getTranslationLanguages()));
    $this->assertSame(['en'], array_keys($pasted_tab->getTranslationLanguages()));
  }

  /**
   * Characterization: the copied paragraph keeps its translations.
   */
  public function testSourceIsUntouched(): void {
    $source = $this->createParagraph('Defense', 'Défense');
    $page = $this->createPage('Space', []);

    $pasted = $this->paste($source, $page);
    $source = $this->reload($source);
    $this->assertNotSame($source->id(), $pasted->id());
    $this->assertSame(['en', 'fr'], array_keys($source->getTranslationLanguages()));
    $this->assertSame('Défense', $source->getTranslation('fr')->get('field_title')->value);
  }

  /**
   * Pastes a paragraph into a page through the route, returns the copy.
   */
  protected function paste(ParagraphInterface $source, NodeInterface $page): ParagraphInterface {
    $session_name = $this->container->get('session_configuration')->getOptions(Request::create('/'))['name'];
    $request = Request::create('/ajax/paragraph-clipboard/paste', 'POST', [], [$session_name => 'session-id'], [], [
      'CONTENT_TYPE' => 'application/json',
    ], json_encode(['paragraph_id' => $source->id(), 'node_id' => $page->id()]));
    $request->headers->set('X-CSRF-Token', $this->container->get('csrf_token')->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY));
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

    $pasted = $this->reload(Paragraph::load(json_decode((string) $response->getContent(), TRUE)['paragraph_id']));
    $this->assertSame($pasted->id(), $this->reload($page)->get('field_vactory_paragraphs')->target_id);
    return $pasted;
  }

  /**
   * Creates a paragraph in English and in French.
   */
  protected function createParagraph(string $title, string $french_title, string $type = 'text', array $values = []): ParagraphInterface {
    $paragraph = Paragraph::create(['type' => $type, 'langcode' => 'en', 'field_title' => $title] + $values);
    $paragraph->addTranslation('fr', ['field_title' => $french_title]);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Creates a page in English, and in French when a French title is given.
   */
  protected function createPage(string $title, array $paragraphs, ?string $french_title = NULL): NodeInterface {
    $page = Node::create([
      'type' => 'page',
      'langcode' => 'en',
      'title' => $title,
      'status' => 1,
      'field_vactory_paragraphs' => $paragraphs,
    ]);
    if ($french_title !== NULL) {
      $page->addTranslation('fr', ['title' => $french_title]);
    }
    $page->save();
    return $page;
  }

  /**
   * Reads an entity again from the database.
   */
  protected function reload(NodeInterface|ParagraphInterface $entity): NodeInterface|ParagraphInterface {
    return $this->container->get('entity_type.manager')->getStorage($entity->getEntityTypeId())->loadUnchanged($entity->id());
  }

  /**
   * Adds a field to a bundle.
   */
  protected function createField(string $entity_type, string $bundle, string $name, string $type, bool $translatable): void {
    if (!FieldStorageConfig::loadByName($entity_type, $name)) {
      FieldStorageConfig::create([
        'entity_type' => $entity_type,
        'field_name' => $name,
        'type' => $type,
        'cardinality' => $type === 'string' ? 1 : -1,
        'settings' => $type === 'string' ? [] : ['target_type' => 'paragraph'],
      ])->save();
    }
    FieldConfig::create([
      'entity_type' => $entity_type,
      'bundle' => $bundle,
      'field_name' => $name,
      'label' => $name,
      'translatable' => $translatable,
    ])->save();
  }

}
