<?php

declare(strict_types=1);

namespace Drupal\copythemeblocks\Form;

use Drupal\copythemeblocks\BlockCopier;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Asks for confirmation before deleting all blocks of a theme region.
 */
class DeleteRegionBlocksForm extends ConfirmFormBase {

  /**
   * The theme machine name.
   */
  protected string $theme = '';

  /**
   * The region machine name.
   */
  protected string $region = '';

  /**
   * Labels for messages: %theme and %region.
   */
  protected array $labels = [];

  public function __construct(
    protected BlockCopier $blockCopier,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('copythemeblocks.block_copier'));
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'copythemeblocks_delete_region_blocks';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?string $theme = NULL, ?string $region = NULL): array {
    $themes = $this->blockCopier->getThemeOptions();
    $regions = $theme !== NULL ? $this->blockCopier->getRegionOptions($theme) : [];
    if (!isset($themes[$theme], $regions[$region])) {
      throw new NotFoundHttpException();
    }
    $this->theme = $theme;
    $this->region = $region;
    $this->labels = ['%theme' => $themes[$theme], '%region' => $regions[$region]];

    $form = parent::buildForm($form, $form_state);
    $form['#cache']['max-age'] = 0;

    $items = [];
    foreach ($this->blockCopier->loadRegionBlocks($theme, $region) as $block) {
      $items[] = $this->t('@label (@id)', ['@label' => $block->label(), '@id' => $block->id()]);
    }
    $form['blocks'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Blocks to be deleted: @count', ['@count' => count($items)]),
      '#items' => $items,
      '#empty' => $this->t('There are no blocks in this region.'),
      '#weight' => -10,
    ];
    if (!$items) {
      $form['actions']['submit']['#access'] = FALSE;
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete all blocks in region %region of theme %theme?', $this->labels);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('This action cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete blocks');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    $query = [];
    foreach (CopyThemeBlocksForm::SELECTION_KEYS as $key) {
      $value = $this->getRequest()->query->get($key);
      if (is_string($value) && $value !== '') {
        $query[$key] = $value;
      }
    }
    return Url::fromRoute('copythemeblocks.form', [], ['query' => $query]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    try {
      $count = $this->blockCopier->deleteRegionBlocks($this->theme, $this->region);
      $this->messenger()->addStatus($this->formatPlural(
        $count,
        'Deleted 1 block from region %region (%theme).',
        'Deleted @count blocks from region %region (%theme).',
        $this->labels,
      ));
    }
    catch (\Throwable $e) {
      $this->logger('copythemeblocks')->error('Deleting blocks failed: @message', ['@message' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Deleting blocks failed: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
