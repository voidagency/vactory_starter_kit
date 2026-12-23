<?php

namespace Drupal\vactory_core\Services;

use Drupal\file\FileInterface;
use enshrined\svgSanitize\Sanitizer;

/**
 * Sanitizes SVG documents with enshrined/svg-sanitize.
 *
 * One place for the rules of the profile: the uploads (SvgSanitizeSubscriber)
 * and the files already saved (drush vactory:svg-sanitize) are sanitized the
 * same way: allowlist of tags and attributes, remote references removed.
 *
 * Redmine #72254.
 */
class SvgSanitizer {

  /**
   * Sanitizes an SVG document.
   *
   * @param string $dirty
   *   The SVG document.
   *
   * @return array
   *   With keys:
   *   - clean: the sanitized document, or FALSE if it cannot be read as SVG;
   *   - issues: the messages of the library, one per element or attribute
   *     removed (or the reason of the refusal). No issue: nothing removed,
   *     the document is only re-serialized.
   */
  public function sanitize(string $dirty): array {
    $sanitizer = new Sanitizer();
    $sanitizer->removeRemoteReferences(TRUE);
    $clean = $sanitizer->sanitize($dirty);
    return [
      'clean' => $clean,
      'issues' => array_column($sanitizer->getXmlIssues(), 'message'),
    ];
  }

  /**
   * Whether the file is an SVG, by its name, its URI or its MIME type.
   */
  public function isSvg(FileInterface $file): bool {
    return strtolower(pathinfo($file->getFilename() ?? '', PATHINFO_EXTENSION)) === 'svg'
      || strtolower(pathinfo($file->getFileUri() ?? '', PATHINFO_EXTENSION)) === 'svg'
      || $file->getMimeType() === 'image/svg+xml';
  }

}
