<?php

declare(strict_types=1);

namespace Drupal\copythemeblocks\Form;

use Drupal\copythemeblocks\BlockCopier;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Form to copy blocks between theme regions or clear a region.
 */
class CopyThemeBlocksForm extends FormBase {

  /**
   * Names of the selection fields; also used as query parameters.
   */
  public const SELECTION_KEYS = [
    'source_theme',
    'source_region',
    'target_theme',
    'target_region',
  ];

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
    return 'copythemeblocks_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    // The block lists below must always be current.
    $form['#cache']['max-age'] = 0;

    $themes = $this->blockCopier->getThemeOptions();
    if (!$themes) {
      $form['empty'] = ['#markup' => $this->t('There are no installed themes.')];
      return $form;
    }

    $default_theme = $this->blockCopier->getDefaultTheme();
    $source_theme = $this->select($form_state, 'source_theme', array_keys($themes), $default_theme);
    $other_themes = array_values(array_diff(array_keys($themes), [$source_theme]));
    $target_theme = $this->select($form_state, 'target_theme', array_keys($themes), $other_themes[0] ?? $source_theme);

    $form['help'] = [
      '#markup' => '<p>' . $this->t('Choose a region of the source theme and a region of the target theme. "Copy blocks" creates in the target region copies of all blocks of the source region, with the same settings, visibility conditions, status and order. "Delete blocks in target region" removes every block of the target region.') . '</p>',
    ];

    $form['source'] = $this->buildSide($form_state, 'source', $this->t('Source: copy blocks from'), $themes, $source_theme);
    $form['target'] = $this->buildSide($form_state, 'target', $this->t('Target: copy blocks to'), $themes, $target_theme);

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['copy'] = [
      '#type' => 'submit',
      '#name' => 'copy',
      '#value' => $this->t('Copy blocks'),
      '#button_type' => 'primary',
      '#submit' => ['::submitCopy'],
    ];
    $form['actions']['delete'] = [
      '#type' => 'submit',
      '#name' => 'delete',
      '#value' => $this->t('Delete blocks in target region'),
      '#button_type' => 'danger',
      '#submit' => ['::submitDelete'],
    ];

    return $form;
  }

  /**
   * Builds the theme/region selectors and block list for one side.
   */
  protected function buildSide(FormStateInterface $form_state, string $side, $title, array $themes, string $theme): array {
    $wrapper_id = 'copythemeblocks-' . $side;
    $regions = $this->blockCopier->getRegionOptions($theme);
    $region = $this->select($form_state, $side . '_region', array_map('strval', array_keys($regions)), 'content');

    $ajax = [
      'callback' => $side === 'source' ? '::ajaxSource' : '::ajaxTarget',
      'wrapper' => $wrapper_id,
    ];

    $element = [
      '#type' => 'fieldset',
      '#title' => $title,
      '#prefix' => '<div id="' . $wrapper_id . '">',
      '#suffix' => '</div>',
    ];
    $element[$side . '_theme'] = [
      '#type' => 'select',
      '#title' => $this->t('Theme'),
      '#options' => $themes,
      // The value is resolved by ::select(), see there.
      '#value' => $theme,
      '#required' => TRUE,
      '#ajax' => $ajax,
    ];
    $element[$side . '_region'] = [
      '#type' => 'select',
      '#title' => $this->t('Region'),
      '#options' => $regions,
      '#value' => $region,
      '#required' => TRUE,
      '#ajax' => $ajax,
    ];

    $rows = [];
    if ($region !== NULL) {
      foreach ($this->blockCopier->loadRegionBlocks($theme, $region) as $block) {
        $rows[] = [
          $block->label(),
          $block->id(),
          $block->getPluginId(),
          $block->getWeight(),
          $block->status() ? $this->t('Enabled') : $this->t('Disabled'),
        ];
      }
    }
    $element['blocks'] = [
      '#theme' => 'table',
      '#caption' => $this->t('Blocks in this region: @count', ['@count' => count($rows)]),
      '#header' => [
        $this->t('Block'),
        $this->t('Machine name'),
        $this->t('Plugin'),
        $this->t('Weight'),
        $this->t('Status'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('There are no blocks in this region.'),
    ];

    return $element;
  }

  /**
   * Picks the selected value of a select element.
   *
   * Order of preference: submitted value, query parameter, preferred value,
   * first option. The result is set as the element's #value, so a submitted
   * value that is no longer an option (a region of the previously selected
   * theme after an AJAX refresh) is replaced instead of being reported as an
   * illegal choice.
   */
  protected function select(FormStateInterface $form_state, string $key, array $allowed, ?string $preferred): ?string {
    $candidates = [
      $form_state->getUserInput()[$key] ?? NULL,
      $this->getRequest()->query->get($key),
      $preferred,
    ];
    foreach ($candidates as $candidate) {
      if (is_string($candidate) && in_array($candidate, $allowed, TRUE)) {
        return $candidate;
      }
    }
    return $allowed[0] ?? NULL;
  }

  /**
   * AJAX callback: refreshes the source fieldset.
   */
  public function ajaxSource(array &$form, FormStateInterface $form_state): array {
    return $form['source'];
  }

  /**
   * AJAX callback: refreshes the target fieldset.
   */
  public function ajaxTarget(array &$form, FormStateInterface $form_state): array {
    return $form['target'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement()['#name'] ?? '';
    [$source_theme, $source_region, $target_theme, $target_region] = $this->getSelection($form_state);

    if ($trigger === 'copy') {
      if ($source_theme === $target_theme && $source_region === $target_region) {
        $form_state->setErrorByName('target_region', $this->t('The source and the target region must differ.'));
      }
      elseif (!$this->blockCopier->loadRegionBlocks($source_theme, $source_region)) {
        $form_state->setErrorByName('source_region', $this->t('There are no blocks to copy in the source region.'));
      }
    }
    elseif ($trigger === 'delete' && !$this->blockCopier->loadRegionBlocks($target_theme, $target_region)) {
      $form_state->setErrorByName('target_region', $this->t('There are no blocks to delete in the target region.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // Each button has its own submit handler.
  }

  /**
   * Submit handler for the "Copy blocks" button.
   */
  public function submitCopy(array &$form, FormStateInterface $form_state): void {
    [$source_theme, $source_region, $target_theme, $target_region] = $this->getSelection($form_state);
    $args = $this->labelArgs($source_theme, $source_region, $target_theme, $target_region);

    try {
      $created = $this->blockCopier->copyRegion($source_theme, $source_region, $target_theme, $target_region);
      $this->messenger()->addStatus($this->formatPlural(
        count($created),
        'Copied 1 block from region %source_region (%source_theme) to region %target_region (%target_theme).',
        'Copied @count blocks from region %source_region (%source_theme) to region %target_region (%target_theme).',
        $args,
      ));
    }
    catch (\Throwable $e) {
      $this->logger('copythemeblocks')->error('Copying blocks failed: @message', ['@message' => $e->getMessage()]);
      $this->messenger()->addError($this->t('Copying blocks failed: @message', ['@message' => $e->getMessage()]));
    }

    $form_state->setRedirect('copythemeblocks.form', [], ['query' => $this->selectionQuery($form_state)]);
  }

  /**
   * Submit handler for the "Delete blocks in target region" button.
   */
  public function submitDelete(array &$form, FormStateInterface $form_state): void {
    [, , $target_theme, $target_region] = $this->getSelection($form_state);
    $form_state->setRedirect(
      'copythemeblocks.delete_confirm',
      ['theme' => $target_theme, 'region' => $target_region],
      ['query' => $this->selectionQuery($form_state)],
    );
  }

  /**
   * Returns [source_theme, source_region, target_theme, target_region].
   */
  protected function getSelection(FormStateInterface $form_state): array {
    return array_map(
      static fn(string $key): string => (string) $form_state->getValue($key),
      self::SELECTION_KEYS,
    );
  }

  /**
   * Returns the current selection as query parameters.
   */
  protected function selectionQuery(FormStateInterface $form_state): array {
    return array_combine(self::SELECTION_KEYS, $this->getSelection($form_state));
  }

  /**
   * Returns human readable theme and region labels for messages.
   */
  protected function labelArgs(string $source_theme, string $source_region, string $target_theme, string $target_region): array {
    $themes = $this->blockCopier->getThemeOptions();
    $source_regions = $this->blockCopier->getRegionOptions($source_theme);
    $target_regions = $this->blockCopier->getRegionOptions($target_theme);
    return [
      '%source_theme' => $themes[$source_theme] ?? $source_theme,
      '%source_region' => $source_regions[$source_region] ?? $source_region,
      '%target_theme' => $themes[$target_theme] ?? $target_theme,
      '%target_region' => $target_regions[$target_region] ?? $target_region,
    ];
  }

}
