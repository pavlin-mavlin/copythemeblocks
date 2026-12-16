<?php

declare(strict_types=1);

namespace Drupal\copythemeblocks;

use Drupal\block\BlockInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ThemeHandlerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Copies and deletes block placements between theme regions.
 */
class BlockCopier {

  /**
   * Maximum length of a generated block ID.
   *
   * Config names are limited to 250 characters, "block.block." takes 12.
   */
  protected const MAX_ID_LENGTH = 200;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ThemeHandlerInterface $themeHandler,
  ) {}

  /**
   * Returns installed, non-hidden themes keyed by machine name.
   *
   * @return string[]
   *   Theme labels keyed by theme machine name.
   */
  public function getThemeOptions(): array {
    $options = [];
    foreach ($this->themeHandler->listInfo() as $name => $theme) {
      if (!empty($theme->info['hidden'])) {
        continue;
      }
      $options[$name] = $theme->info['name'] ?? $name;
    }
    asort($options, SORT_NATURAL | SORT_FLAG_CASE);
    return $options;
  }

  /**
   * Returns the machine name of the default theme.
   */
  public function getDefaultTheme(): string {
    return $this->themeHandler->getDefault();
  }

  /**
   * Returns the visible regions of a theme keyed by machine name.
   *
   * Hidden regions (page_top, page_bottom, ...) are skipped, just like on the
   * core block layout page.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Region labels keyed by region machine name.
   */
  public function getRegionOptions(string $theme): array {
    $themes = $this->themeHandler->listInfo();
    if (!isset($themes[$theme])) {
      return [];
    }
    $info = $themes[$theme]->info;
    $hidden = $info['regions_hidden'] ?? [];
    $options = [];
    foreach ($info['regions'] ?? [] as $name => $label) {
      if (!in_array($name, $hidden, TRUE)) {
        // phpcs:ignore Drupal.Semantics.FunctionT.NotLiteralString
        $options[$name] = new TranslatableMarkup((string) $label);
      }
    }
    return $options;
  }

  /**
   * Loads the blocks of a theme region in their display order.
   *
   * @return \Drupal\block\BlockInterface[]
   *   Blocks keyed by ID, sorted by weight and then by label.
   */
  public function loadRegionBlocks(string $theme, string $region): array {
    /** @var \Drupal\block\BlockInterface[] $blocks */
    $blocks = $this->getStorage()->loadByProperties([
      'theme' => $theme,
      'region' => $region,
    ]);
    uasort($blocks, static function (BlockInterface $a, BlockInterface $b): int {
      return ($a->getWeight() <=> $b->getWeight())
        ?: strnatcasecmp((string) $a->label(), (string) $b->label());
    });
    return $blocks;
  }

  /**
   * Copies all blocks of a source region into a target region.
   *
   * Every copy keeps the plugin, its settings, visibility conditions, status,
   * weight and third party settings of the original block.
   *
   * @return \Drupal\block\BlockInterface[]
   *   The newly created blocks, in the original order.
   */
  public function copyRegion(string $source_theme, string $source_region, string $target_theme, string $target_region): array {
    $created = [];
    $reserved = [];
    foreach ($this->loadRegionBlocks($source_theme, $source_region) as $block) {
      $id = $this->generateBlockId($block, $source_theme, $target_theme, $reserved);
      $reserved[$id] = TRUE;

      $copy = $block->createDuplicateBlock($id, $target_theme);
      $copy->setRegion($target_region);
      $copy->setWeight($block->getWeight());
      $copy->save();
      $created[] = $copy;
    }
    return $created;
  }

  /**
   * Deletes all blocks of a theme region.
   *
   * @return int
   *   The number of deleted blocks.
   */
  public function deleteRegionBlocks(string $theme, string $region): int {
    $blocks = $this->loadRegionBlocks($theme, $region);
    if ($blocks) {
      $this->getStorage()->delete($blocks);
    }
    return count($blocks);
  }

  /**
   * Builds a free block ID for a copy, following core's "theme_name" style.
   *
   * Example: "olivero_branding" copied to Claro becomes "claro_branding",
   * then "claro_branding_2" if that ID is taken.
   */
  protected function generateBlockId(BlockInterface $block, string $source_theme, string $target_theme, array $reserved): string {
    $base = (string) $block->id();
    if ($source_theme !== $target_theme) {
      $prefix = $source_theme . '_';
      if (str_starts_with($base, $prefix)) {
        $base = substr($base, strlen($prefix));
      }
      $base = $target_theme . '_' . $base;
    }
    $base = substr($base, 0, self::MAX_ID_LENGTH);

    $storage = $this->getStorage();
    $id = $base;
    $i = 2;
    while (isset($reserved[$id]) || $storage->load($id) !== NULL) {
      $id = $base . '_' . $i++;
    }
    return $id;
  }

  /**
   * Returns the block entity storage.
   */
  protected function getStorage(): EntityStorageInterface {
    return $this->entityTypeManager->getStorage('block');
  }

}
