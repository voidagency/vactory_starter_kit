<?php

namespace Drupal\vactory_icon;

use Drupal\Component\Serialization\Json;
use enshrined\svgSanitize\Sanitizer;

/**
 * Reads the files of an Icomoon font package from a zip archive.
 *
 * Only the files the Icomoon provider uses are kept: selection.json, the
 * stylesheets at the root of the archive and the fonts of the fonts folder.
 * Any other file (demo page, scripts, readme…) is skipped, and an SVG font is
 * kept as sanitized. An archive with an unsafe path, too many entries or
 * oversized files is refused as a whole.
 */
final class IcomoonArchive {

  /**
   * Most entries an archive may have.
   */
  public const MAX_ENTRIES = 5000;

  /**
   * Largest size of one kept file, in bytes.
   */
  public const MAX_FILE_SIZE = 10 * 1024 * 1024;

  /**
   * Largest size of all kept files, in bytes.
   */
  public const MAX_TOTAL_SIZE = 20 * 1024 * 1024;

  /**
   * Files a kept archive must have.
   */
  private const REQUIRED = ['selection.json', 'style.css'];

  /**
   * Paths of the files kept from an Icomoon package.
   */
  private const EXPECTED = [
    '#^selection\.json$#',
    '#^[A-Za-z0-9][A-Za-z0-9 ._-]*\.s?css$#',
    '#^fonts/[A-Za-z0-9][A-Za-z0-9 ._-]*\.(eot|svg|ttf|woff2?)$#',
  ];

  /**
   * Reads the expected files of an archive.
   *
   * @param string $path
   *   Local path of the zip archive.
   *
   * @return array{files: array<string, string>, skipped: string[]}
   *   Contents of the kept files keyed by relative path, and the paths of the
   *   skipped files.
   *
   * @throws \Drupal\vactory_icon\IcomoonArchiveException
   *   When the archive cannot be read or is refused.
   */
  public static function read(string $path): array {
    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::RDONLY) !== TRUE) {
      throw new IcomoonArchiveException('the file is not a readable zip archive');
    }
    try {
      return self::readEntries($zip);
    }
    finally {
      $zip->close();
    }
  }

  /**
   * Reads and checks every entry of an open archive.
   */
  private static function readEntries(\ZipArchive $zip): array {
    if ($zip->numFiles > self::MAX_ENTRIES) {
      throw new IcomoonArchiveException(sprintf('more than %d entries', self::MAX_ENTRIES));
    }
    $files = [];
    $skipped = [];
    $total = 0;
    for ($index = 0; $index < $zip->numFiles; $index++) {
      $name = (string) $zip->getNameIndex($index);
      if (!self::isSafePath($name)) {
        throw new IcomoonArchiveException('an entry has an unsafe path');
      }
      if (str_ends_with($name, '/')) {
        continue;
      }
      $contents = self::keptContents($zip, $index, $name);
      if ($contents === NULL) {
        $skipped[] = $name;
        continue;
      }
      $total += strlen($contents);
      if ($total > self::MAX_TOTAL_SIZE) {
        throw new IcomoonArchiveException(sprintf('the files are larger than %d bytes', self::MAX_TOTAL_SIZE));
      }
      $files[$name] = $contents;
    }
    self::checkRequired($files);
    return ['files' => $files, 'skipped' => $skipped];
  }

  /**
   * Contents of an entry to keep, or NULL for an entry to skip.
   */
  private static function keptContents(\ZipArchive $zip, int $index, string $name): ?string {
    if (!self::isExpected($name)) {
      return NULL;
    }
    $contents = self::readEntry($zip, $index);
    return str_ends_with(strtolower($name), '.svg') ? self::sanitizedSvgFont($contents) : $contents;
  }

  /**
   * Reads one entry, at most MAX_FILE_SIZE bytes.
   */
  private static function readEntry(\ZipArchive $zip, int $index): string {
    $stat = $zip->statIndex($index);
    if ($stat === FALSE || $stat['size'] > self::MAX_FILE_SIZE) {
      throw new IcomoonArchiveException(sprintf('a file is larger than %d bytes', self::MAX_FILE_SIZE));
    }
    $contents = $zip->getFromIndex($index, self::MAX_FILE_SIZE + 1);
    if ($contents === FALSE || strlen($contents) > self::MAX_FILE_SIZE) {
      throw new IcomoonArchiveException('a file cannot be read');
    }
    return $contents;
  }

  /**
   * Sanitized SVG font, or NULL for an SVG to skip.
   *
   * The SVG is sanitized by enshrined/svg-sanitize, like the SVG files
   * uploaded to the site (vactory_core), with the elements and attributes of
   * an SVG font only: any other element, event handler, link or remote
   * reference is removed, and a document type with its own declarations makes
   * the SVG unreadable. An SVG that cannot be read, or that has no font left,
   * is skipped.
   */
  private static function sanitizedSvgFont(string $contents): ?string {
    $allowlist = new SvgFontAllowlist();
    $sanitizer = new Sanitizer();
    $sanitizer->setAllowedTags($allowlist);
    $sanitizer->setAllowedAttrs($allowlist);
    $sanitizer->removeRemoteReferences(TRUE);
    $clean = $sanitizer->sanitize($contents);
    if (!is_string($clean) || $clean === '') {
      return NULL;
    }
    $document = new \DOMDocument();
    $previous = libxml_use_internal_errors(TRUE);
    $loaded = $document->loadXML($clean, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return $loaded && $document->getElementsByTagName('glyph')->length ? $clean : NULL;
  }

  /**
   * Whether an entry path stays inside the extraction folder.
   */
  private static function isSafePath(string $name): bool {
    if ($name === '' || preg_match('#[\x00-\x1f\\\\:]#', $name) || str_starts_with($name, '/')) {
      return FALSE;
    }
    $segments = explode('/', str_ends_with($name, '/') ? substr($name, 0, -1) : $name);
    return !array_intersect($segments, ['', '.', '..']);
  }

  /**
   * Whether an entry path is one of the files an Icomoon package has.
   */
  private static function isExpected(string $name): bool {
    foreach (self::EXPECTED as $pattern) {
      if (preg_match($pattern, $name)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Checks the kept files give a usable icon set.
   */
  private static function checkRequired(array $files): void {
    foreach (self::REQUIRED as $name) {
      if (!isset($files[$name])) {
        throw new IcomoonArchiveException(sprintf('%s is missing', $name));
      }
    }
    if (!is_array(Json::decode($files['selection.json']))) {
      throw new IcomoonArchiveException('selection.json is not valid JSON');
    }
  }

}
