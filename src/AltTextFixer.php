<?php

declare(strict_types=1);

namespace Drupal\alt_text_fixer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Psr\Log\LoggerInterface;

/**
 * Scan, Fix all and Undo, in small batches.
 *
 * Sources: formatted text fields (text_with_summary, text_long, text) and
 * core image fields on nodes and custom blocks. Every write goes through the
 * entity API as a new revision with the log message "Alt Text Fixer", so the
 * change shows in the revision history and access, hooks and caches behave as
 * for a normal edit.
 */
class AltTextFixer {

  /**
   * Table with the results of the last scan.
   */
  public const T_ITEMS = 'alt_text_fixer_items';

  /**
   * Table with the original alt (and exact <img> tag) of every changed image.
   */
  public const T_ORIG = 'alt_text_fixer_originals';

  /**
   * Content entity types scanned, in this order, when they exist.
   */
  public const ENTITY_TYPES = ['node', 'block_content'];

  /**
   * Field types holding HTML, with the properties that hold it.
   */
  public const TEXT_FIELD_TYPES = [
    'text_with_summary' => ['value', 'summary'],
    'text_long' => ['value'],
    'text' => ['value'],
  ];

  /**
   * Revision log message of every change made by this module.
   */
  public const REVISION_LOG = 'Alt Text Fixer';

  /**
   * Revision log message of an undo.
   */
  public const REVISION_LOG_UNDO = 'Alt Text Fixer: undo';

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected ConfigFactoryInterface $configFactory,
    protected LanguageManagerInterface $languageManager,
    protected AccountProxyInterface $currentUser,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Entity types of this site that are scanned.
   *
   * @return string[]
   *   Entity type IDs.
   */
  public function entityTypes(): array {
    return array_values(array_filter(self::ENTITY_TYPES, fn ($t) => $this->entityTypeManager->hasDefinition($t)));
  }

  /**
   * Number of entities of one type, for the progress bar.
   *
   * @param string $entityType
   *   Entity type ID.
   *
   * @return int
   *   Entity count.
   */
  public function countEntities(string $entityType): int {
    return (int) $this->entityTypeManager->getStorage($entityType)->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /* ---------------------------------------------------------------- Summary */

  /**
   * Numbers for the main screen.
   *
   * @return array
   *   Keys: scanned, with_issue, fixable, camera, last_scan, score, undo,
   *   undo_failed, issues.
   */
  public function getSummary(): array {
    $q = $this->database->select(self::T_ITEMS, 'i');
    $q->addExpression('COUNT(*)', 'scanned');
    $q->addExpression("SUM(CASE WHEN issues <> '' AND status <> 'fixed' THEN 1 ELSE 0 END)", 'with_issue');
    $q->addExpression("SUM(CASE WHEN fixable = 1 AND status = '' THEN 1 ELSE 0 END)", 'fixable');
    $q->addExpression('SUM(camera)', 'camera');
    $q->addExpression('MAX(scanned)', 'last_scan');
    $row = $q->execute()->fetchAssoc() ?: [];

    $undo = (int) $this->database->select(self::T_ORIG, 'o')->countQuery()->execute()->fetchField();
    $undoFailed = (int) $this->database->select(self::T_ORIG, 'o')
      ->condition('undo_failed', 1)
      ->countQuery()->execute()->fetchField();

    $scanned = (int) ($row['scanned'] ?? 0);
    $withIssue = (int) ($row['with_issue'] ?? 0);

    return [
      'scanned' => $scanned,
      'with_issue' => $withIssue,
      'fixable' => (int) ($row['fixable'] ?? 0),
      'camera' => (int) ($row['camera'] ?? 0),
      'last_scan' => empty($row['last_scan']) ? NULL : (int) $row['last_scan'],
      'score' => Evaluator::score($scanned, $withIssue),
      'undo' => $undo,
      'undo_failed' => $undoFailed,
      'issues' => $this->issueCounts(),
    ];
  }

  /**
   * Counts the open issues by code.
   *
   * @return array
   *   Issue code => number of images still open with it.
   */
  protected function issueCounts(): array {
    $out = [];
    $lists = $this->database->select(self::T_ITEMS, 'i')
      ->fields('i', ['issues'])
      ->condition('issues', '', '<>')
      ->condition('status', 'fixed', '<>')
      ->execute()
      ->fetchCol();

    foreach ($lists as $list) {
      foreach (explode(',', (string) $list) as $code) {
        $out[$code] = ($out[$code] ?? 0) + 1;
      }
    }
    arsort($out);
    return $out;
  }

  /**
   * Dry-run preview: exactly what Fix all would write.
   *
   * @param int $limit
   *   Maximum rows.
   *
   * @return object[]
   *   Rows of the items table.
   */
  public function getPreview(int $limit = 200): array {
    return $this->database->select(self::T_ITEMS, 'i')
      ->fields('i')
      ->condition('fixable', 1)
      ->condition('status', '')
      ->orderBy('id')
      ->range(0, $limit)
      ->execute()
      ->fetchAll();
  }

  /**
   * Images with a problem that Fix all does not change: to review by hand.
   *
   * @param int $limit
   *   Maximum rows.
   *
   * @return object[]
   *   Rows of the items table.
   */
  public function getManual(int $limit = 100): array {
    return $this->database->select(self::T_ITEMS, 'i')
      ->fields('i')
      ->condition('issues', '', '<>')
      ->condition('fixable', 0)
      ->condition('status', 'fixed', '<>')
      ->orderBy('id')
      ->range(0, $limit)
      ->execute()
      ->fetchAll();
  }

  /* ------------------------------------------------------------------- Scan */

  /**
   * Empties the results table before a new scan. Undo copies are kept.
   */
  public function startScan(): void {
    $this->database->truncate(self::T_ITEMS)->execute();
  }

  /**
   * Scans one batch of entities of one type.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param int $afterId
   *   Last entity ID done (0 = start).
   * @param int $size
   *   Entities per batch.
   *
   * @return array
   *   Keys: after (last ID done), done (no more entities), entities, images.
   */
  public function scanBatch(string $entityType, int $afterId, int $size): array {
    $size = max(1, min(200, $size));
    $storage = $this->entityTypeManager->getStorage($entityType);
    $idKey = $this->entityTypeManager->getDefinition($entityType)->getKey('id');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition($idKey, $afterId, '>')
      ->sort($idKey)
      ->range(0, $size)
      ->execute();

    $lang = $this->siteLang();
    $now = $this->time->getRequestTime();
    $images = 0;
    $last = $afterId;

    foreach ($storage->loadMultiple($ids) as $entity) {
      $last = max($last, (int) $entity->id());
      if (!$entity instanceof ContentEntityInterface) {
        continue;
      }
      foreach ($entity->getTranslationLanguages() as $langcode => $language) {
        $translation = $entity->getTranslation($langcode);
        $itemLang = $lang;
        // A translation's own language beats the site language.
        if (empty($lang['forced']) && ($l = Rules::normLang($langcode))) {
          $itemLang['lang'] = $l;
        }
        foreach ($this->collect($translation) as $img) {
          $ev = Evaluator::evaluate($img, [], $itemLang);
          $this->insertItem($translation, $img, $ev, $now);
          $images++;
        }
      }
    }

    return [
      'after' => $last,
      'done' => count($ids) < $size,
      'entities' => count($ids),
      'images' => $images,
    ];
  }

  /**
   * Marks duplicate alts; possible only once every image is scanned.
   */
  public function finishScan(): void {
    $q = $this->database->select(self::T_ITEMS, 'i')
      ->fields('i', ['alt_key'])
      ->condition('alt_key', '', '<>')
      ->groupBy('alt_key');
    $q->having('COUNT(*) > 1');
    $keys = $q->execute()->fetchCol();

    foreach ($keys as $key) {
      $rows = $this->database->select(self::T_ITEMS, 'i')
        ->fields('i', ['id', 'issues', 'item_title', 'alt_key'])
        ->condition('alt_key', $key)
        ->execute()
        ->fetchAll();

      foreach ($rows as $row) {
        $issues = array_filter(explode(',', (string) $row->issues));
        $issues[] = 'duplicate';
        if (Rules::lower(Rules::clean($row->item_title)) === $row->alt_key) {
          $issues[] = 'title_only';
        }
        $this->database->update(self::T_ITEMS)
          ->fields(['issues' => implode(',', array_values(array_unique($issues)))])
          ->condition('id', (int) $row->id)
          ->execute();
      }
    }
  }

  /**
   * Images of one entity translation, with the context the rules use.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   One translation of an entity.
   *
   * @return array
   *   One entry per image: field (field|delta|property), index, src, alt,
   *   caption, title, parent_title, heading, position, decorative.
   */
  public function collect(ContentEntityInterface $entity): array {
    $out = [];
    $title = (string) $entity->label();

    foreach ($entity->getFieldDefinitions() as $name => $definition) {
      $type = $definition->getType();

      if (isset(self::TEXT_FIELD_TYPES[$type])) {
        foreach ($entity->get($name) as $delta => $item) {
          foreach (self::TEXT_FIELD_TYPES[$type] as $prop) {
            $html = (string) $item->get($prop)->getValue();
            if ($html === '' || stripos($html, '<img') === FALSE) {
              continue;
            }
            foreach (HtmlImages::find($html) as $i => $img) {
              $caption = HtmlImages::figcaption($html, $img['offset']);
              $out[] = [
                'field' => $name . '|' . $delta . '|' . $prop,
                'index' => $i,
                'src' => $img['src'],
                'alt' => $img['alt'],
                'caption' => $caption !== '' ? $caption : Rules::clean($img['caption_attr']),
                'title' => $img['title'],
                'parent_title' => $title,
                'heading' => Rules::headingNear($html, [$img['tag']]),
                'position' => $i + 1,
                'decorative' => $img['decorative'],
              ];
            }
          }
        }
      }
      elseif ($type === 'image') {
        // A field with the alt input switched off was set up for images that
        // need none: treat its images as decorative.
        $altEnabled = (bool) ($definition->getSetting('alt_field') ?? TRUE);
        foreach ($entity->get($name) as $delta => $item) {
          $src = $this->imageUri($item);
          if ($src === '') {
            continue;
          }
          $alt = $item->get('alt')->getValue();
          $out[] = [
            'field' => $name . '|' . $delta . '|alt',
            'index' => 0,
            'src' => $src,
            'alt' => $alt === NULL ? NULL : (string) $alt,
            'caption' => '',
            'title' => (string) $item->get('title')->getValue(),
            'parent_title' => $title,
            'heading' => '',
            'position' => $delta + 1,
            'decorative' => !$altEnabled,
          ];
        }
      }
    }
    return $out;
  }

  /**
   * File URI of an image field item, or an empty string.
   *
   * @param mixed $item
   *   An image field item.
   *
   * @return string
   *   The file URI, for example public://2026-12/IMG_1234.jpg.
   */
  protected function imageUri($item): string {
    $file = $item->entity ?? NULL;
    return $file && method_exists($file, 'getFileUri') ? (string) $file->getFileUri() : '';
  }

  /**
   * Stores one scan record.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation the image is in.
   * @param array $img
   *   Entry from collect().
   * @param array $ev
   *   Result of Evaluator::evaluate().
   * @param int $now
   *   Scan time.
   */
  protected function insertItem(ContentEntityInterface $entity, array $img, array $ev, int $now): void {
    $alt = $img['alt'];
    $this->database->insert(self::T_ITEMS)
      ->fields([
        'entity_type' => $entity->getEntityTypeId(),
        'entity_id' => (int) $entity->id(),
        'langcode' => $entity->language()->getId(),
        'field' => $img['field'],
        'img_index' => (int) $img['index'],
        'src' => mb_substr((string) $img['src'], 0, 2048),
        'item_title' => mb_substr((string) $entity->label(), 0, 255),
        'has_alt' => $alt === NULL ? 0 : 1,
        'current_alt' => $alt,
        'alt_key' => mb_substr(Rules::lower(Rules::clean((string) $alt)), 0, 191),
        'issues' => implode(',', $ev['issues']),
        'camera' => $ev['camera'] ? 1 : 0,
        'suggestion' => mb_substr($ev['suggestion'], 0, 255),
        'confidence' => $ev['confidence'],
        'lang' => $ev['lang'],
        'fixable' => $ev['fixable'] ? 1 : 0,
        'status' => '',
        'scanned' => $now,
      ])
      ->execute();
  }

  /**
   * Site language and the owner's language setting.
   *
   * @return array
   *   Result of Rules::detectLang().
   */
  public function siteLang(): array {
    $mode = (string) ($this->configFactory->get('alt_text_fixer.settings')->get('language') ?? 'auto');
    $locale = $this->languageManager->getDefaultLanguage()->getId();
    $titles = [];

    if ($this->entityTypeManager->hasDefinition('node') && $this->database->schema()->tableExists('node_field_data')) {
      $titles = $this->database->select('node_field_data', 'n')
        ->fields('n', ['title'])
        ->orderBy('nid', 'DESC')
        ->range(0, 50)
        ->execute()
        ->fetchCol();
    }
    return Rules::detectLang($mode, $locale, $titles);
  }

  /* ---------------------------------------------------------------- Fix all */

  /**
   * Number of images Fix all would still change.
   *
   * @return int
   *   Pending fixes.
   */
  public function countPending(): int {
    return (int) $this->database->select(self::T_ITEMS, 'i')
      ->condition('fixable', 1)
      ->condition('status', '')
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Applies the suggestions for a batch of entities.
   *
   * @param int $size
   *   Entities per batch.
   *
   * @return array
   *   Keys: fixed, skipped, remaining.
   */
  public function fixBatch(int $size): array {
    $fixed = 0;
    $skipped = 0;
    $q = $this->database->select(self::T_ITEMS, 'i')
      ->fields('i', ['entity_type', 'entity_id'])
      ->condition('fixable', 1)
      ->condition('status', '')
      ->distinct()
      ->range(0, max(1, min(100, $size)));

    foreach ($q->execute()->fetchAll() as $t) {
      [$f, $s] = $this->fixEntity((string) $t->entity_type, (int) $t->entity_id);
      $fixed += $f;
      $skipped += $s;
    }
    return ['fixed' => $fixed, 'skipped' => $skipped, 'remaining' => $this->countPending()];
  }

  /**
   * Applies the pending suggestions of one entity, all translations.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param int $id
   *   Entity ID.
   *
   * @return int[]
   *   Fixed count, skipped count.
   */
  protected function fixEntity(string $entityType, int $id): array {
    $rows = $this->database->select(self::T_ITEMS, 'i')
      ->fields('i')
      ->condition('entity_type', $entityType)
      ->condition('entity_id', $id)
      ->condition('fixable', 1)
      ->condition('status', '')
      ->execute()
      ->fetchAll();

    $entity = $this->loadWritable($entityType, $id);
    if (!$entity) {
      $this->setStatus(array_column($rows, 'id'), 'skipped');
      return [0, count($rows)];
    }

    $done = [];
    $missed = [];
    $origs = [];

    foreach ($rows as $row) {
      if (!$entity->hasTranslation($row->langcode)) {
        $missed[] = (int) $row->id;
        continue;
      }
      $res = $this->applyOne($entity->getTranslation($row->langcode), $row, (string) $row->suggestion);
      if ($res === NULL) {
        $missed[] = (int) $row->id;
        continue;
      }
      $done[] = (int) $row->id;
      $origs[] = [$row, $res];
    }

    if ($done) {
      $transaction = $this->database->startTransaction();
      try {
        $this->saveRevision($entity, self::REVISION_LOG);
        foreach ($origs as [$row, $res]) {
          $this->keepOriginal($row, $res);
        }
        $this->setStatus($done, 'fixed');
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        // Only the content type and ID are logged: the exception text can
        // carry field values, which may hold personal data.
        $this->logger->error('Alt Text Fixer could not save @type @id; the content was left unchanged.', [
          '@type' => $entityType,
          '@id' => $id,
        ]);
        unset($transaction);
        $this->setStatus(array_merge($done, $missed), 'skipped');
        return [0, count($rows)];
      }
      unset($transaction);
    }

    $this->setStatus($missed, 'skipped');
    return [count($done), count($missed)];
  }

  /**
   * Writes one alt into the entity in memory.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation to change.
   * @param object $row
   *   Row of the items table or the originals table.
   * @param string|null $alt
   *   New alt, or NULL to remove the attribute.
   *
   * @return array|null
   *   What was there before (keys existed, alt, old_tag, new_tag), or NULL
   *   when the image changed since the scan.
   */
  protected function applyOne(ContentEntityInterface $entity, object $row, ?string $alt): ?array {
    $loc = $this->locateField($entity, (string) $row->field);
    if (!$loc) {
      return NULL;
    }
    [$item, $prop, $isImage] = $loc;

    if ($isImage) {
      if ($this->imageUri($item) !== (string) $row->src) {
        return NULL;
      }
      $before = $item->get('alt')->getValue();
      $before = $before === NULL ? NULL : (string) $before;
      if (!$this->sameAsScan($row, $before)) {
        return NULL;
      }
      $item->set('alt', $alt ?? '');
      return ['existed' => $before !== NULL, 'alt' => $before, 'old_tag' => NULL, 'new_tag' => NULL];
    }

    $html = (string) $item->get($prop)->getValue();
    $images = HtmlImages::find($html);
    $i = HtmlImages::locate($images, (int) $row->img_index, (string) $row->src);
    if ($i === NULL || !$this->sameAsScan($row, $images[$i]['alt'])) {
      return NULL;
    }

    $old = $images[$i]['tag'];
    $new = HtmlImages::setAlt($old, $alt);
    $item->set($prop, HtmlImages::replaceAt($html, $images[$i]['offset'], $old, $new));

    return ['existed' => $images[$i]['alt'] !== NULL, 'alt' => $images[$i]['alt'], 'old_tag' => $old, 'new_tag' => $new];
  }

  /**
   * Finds the field item a stored "field|delta|property" key points at.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation.
   * @param string $key
   *   Field key as stored by collect().
   *
   * @return array|null
   *   The item, the property name and TRUE for an image field; NULL when the
   *   field or delta is gone.
   */
  protected function locateField(ContentEntityInterface $entity, string $key): ?array {
    $parts = explode('|', $key);
    if (count($parts) !== 3) {
      return NULL;
    }
    [$name, $delta, $prop] = $parts;
    if (!$entity->hasField($name)) {
      return NULL;
    }
    $type = $entity->getFieldDefinition($name)->getType();
    $item = $entity->get($name)->get((int) $delta);
    if (!$item) {
      return NULL;
    }
    if ($type === 'image' && $prop === 'alt') {
      return [$item, 'alt', TRUE];
    }
    if (isset(self::TEXT_FIELD_TYPES[$type]) && in_array($prop, self::TEXT_FIELD_TYPES[$type], TRUE)) {
      return [$item, $prop, FALSE];
    }
    return NULL;
  }

  /**
   * TRUE when the image still has the alt the scan saw.
   *
   * @param object $row
   *   Row of the items table.
   * @param string|null $now
   *   Alt found now, NULL when absent.
   *
   * @return bool
   *   TRUE when nobody edited the alt in between.
   */
  protected function sameAsScan(object $row, ?string $now): bool {
    return ((int) $row->has_alt === 1) === ($now !== NULL) && (string) $row->current_alt === (string) $now;
  }

  /**
   * Loads an entity the current user may update, with no pending draft.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param int $id
   *   Entity ID.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The default revision, or NULL when it is gone or may not be written.
   */
  protected function loadWritable(string $entityType, int $id): ?ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage($entityType);
    $entity = $storage->load($id);

    if (!$entity instanceof ContentEntityInterface || !$entity->access('update', $this->currentUser)) {
      return NULL;
    }

    // A newer draft (content moderation) would be overwritten or lose the
    // change: leave such content for the editor.
    if ($storage instanceof RevisionableStorageInterface && $entity->getEntityType()->isRevisionable()) {
      $latest = $storage->getLatestRevisionId($id);
      if ($latest !== NULL && (int) $latest !== (int) $entity->getRevisionId()) {
        return NULL;
      }
    }
    return $entity;
  }

  /**
   * Saves through the entity API, as a new revision when supported.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity, changed in memory.
   * @param string $message
   *   Revision log message.
   */
  protected function saveRevision(ContentEntityInterface $entity, string $message): void {
    if ($entity->getEntityType()->isRevisionable()) {
      $entity->setNewRevision(TRUE);
      if ($entity instanceof RevisionLogInterface) {
        $entity->setRevisionLogMessage($message);
        $entity->setRevisionUserId((int) $this->currentUser->id());
        $entity->setRevisionCreationTime($this->time->getRequestTime());
      }
    }
    $entity->save();
  }

  /**
   * Keeps the original alt the first time an image is changed.
   *
   * @param object $row
   *   Row of the items table.
   * @param array $res
   *   Result of applyOne().
   */
  protected function keepOriginal(object $row, array $res): void {
    $existing = $this->database->select(self::T_ORIG, 'o')
      ->fields('o', ['id'])
      ->condition('entity_type', $row->entity_type)
      ->condition('entity_id', (int) $row->entity_id)
      ->condition('langcode', $row->langcode)
      ->condition('field', $row->field)
      ->condition('img_index', (int) $row->img_index)
      ->execute()
      ->fetchField();

    if ($existing) {
      // Changed before: keep the first original, remember the latest write.
      $this->database->update(self::T_ORIG)
        ->fields(['written_tag' => $res['new_tag']])
        ->condition('id', (int) $existing)
        ->execute();
      return;
    }

    $this->database->insert(self::T_ORIG)
      ->fields([
        'entity_type' => $row->entity_type,
        'entity_id' => (int) $row->entity_id,
        'langcode' => $row->langcode,
        'field' => $row->field,
        'img_index' => (int) $row->img_index,
        'src' => (string) $row->src,
        'alt_existed' => $res['existed'] ? 1 : 0,
        'original_alt' => $res['alt'],
        'original_tag' => $res['old_tag'],
        'written_tag' => $res['new_tag'],
        'undo_failed' => 0,
        'created' => $this->time->getRequestTime(),
      ])
      ->execute();
  }

  /**
   * Sets the status of scan records.
   *
   * @param int[] $ids
   *   Item IDs.
   * @param string $status
   *   Either "fixed" or "skipped".
   */
  protected function setStatus(array $ids, string $status): void {
    $ids = array_map('intval', $ids);
    if (!$ids) {
      return;
    }
    $q = $this->database->update(self::T_ITEMS)
      ->fields(['status' => $status])
      ->condition('id', $ids, 'IN');
    if ($status === 'fixed') {
      $q->expression('current_alt', 'suggestion')->expression('has_alt', '1');
    }
    $q->execute();
  }

  /* ------------------------------------------------------------------- Undo */

  /**
   * Number of images Undo would still restore.
   *
   * @return int
   *   Pending restores.
   */
  public function countUndoPending(): int {
    return (int) $this->database->select(self::T_ORIG, 'o')
      ->condition('undo_failed', 0)
      ->countQuery()->execute()->fetchField();
  }

  /**
   * Puts back the alt each image had before this module first changed it.
   *
   * @param int $size
   *   Entities per batch.
   *
   * @return array
   *   Keys: restored, skipped, remaining.
   */
  public function undoBatch(int $size): array {
    $restored = 0;
    $skipped = 0;
    $q = $this->database->select(self::T_ORIG, 'o')
      ->fields('o', ['entity_type', 'entity_id'])
      ->condition('undo_failed', 0)
      ->distinct()
      ->range(0, max(1, min(100, $size)));

    foreach ($q->execute()->fetchAll() as $t) {
      [$r, $s] = $this->undoEntity((string) $t->entity_type, (int) $t->entity_id);
      $restored += $r;
      $skipped += $s;
    }
    return ['restored' => $restored, 'skipped' => $skipped, 'remaining' => $this->countUndoPending()];
  }

  /**
   * Lets Undo try again the images it could not restore last time.
   */
  public function resetUndoFailures(): void {
    $this->database->update(self::T_ORIG)->fields(['undo_failed' => 0])->execute();
  }

  /**
   * Restores one entity, all translations.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param int $id
   *   Entity ID.
   *
   * @return int[]
   *   Restored count, skipped count.
   */
  protected function undoEntity(string $entityType, int $id): array {
    $rows = $this->database->select(self::T_ORIG, 'o')
      ->fields('o')
      ->condition('entity_type', $entityType)
      ->condition('entity_id', $id)
      ->condition('undo_failed', 0)
      ->execute()
      ->fetchAll();

    $storage = $this->entityTypeManager->getStorage($entityType);
    if (!$storage->load($id)) {
      // The content was deleted: nothing left to restore.
      $this->deleteOriginals(array_column($rows, 'id'));
      return [0, count($rows)];
    }

    $entity = $this->loadWritable($entityType, $id);
    if (!$entity) {
      $this->markUndoFailed(array_column($rows, 'id'));
      return [0, count($rows)];
    }

    $done = [];
    $failed = [];
    foreach ($rows as $o) {
      if ($entity->hasTranslation($o->langcode) && $this->restoreOne($entity->getTranslation($o->langcode), $o)) {
        $done[] = $o;
      }
      else {
        $failed[] = (int) $o->id;
      }
    }

    if ($done) {
      $transaction = $this->database->startTransaction();
      try {
        $this->saveRevision($entity, self::REVISION_LOG_UNDO);
        $this->deleteOriginals(array_map(static fn ($o) => (int) $o->id, $done));
        foreach ($done as $o) {
          $this->markItemRestored($o);
        }
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        $this->logger->error('Alt Text Fixer could not undo @type @id; the content was left unchanged.', [
          '@type' => $entityType,
          '@id' => $id,
        ]);
        unset($transaction);
        $this->markUndoFailed(array_column($rows, 'id'));
        return [0, count($rows)];
      }
      unset($transaction);
    }

    $this->markUndoFailed($failed);
    return [count($done), count($failed)];
  }

  /**
   * Restores one image in the entity in memory.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation.
   * @param object $o
   *   Row of the originals table.
   *
   * @return bool
   *   TRUE when restored.
   */
  protected function restoreOne(ContentEntityInterface $entity, object $o): bool {
    $original = (int) $o->alt_existed === 1 ? (string) $o->original_alt : NULL;
    $loc = $this->locateField($entity, (string) $o->field);
    if (!$loc) {
      return FALSE;
    }
    [$item, $prop, $isImage] = $loc;

    if ($isImage) {
      if ($this->imageUri($item) !== (string) $o->src) {
        return FALSE;
      }
      // Image fields store "no alt" as NULL; keep that difference.
      $item->set('alt', $original);
      return TRUE;
    }

    $html = (string) $item->get($prop)->getValue();
    $images = HtmlImages::find($html);
    $i = HtmlImages::locate($images, (int) $o->img_index, (string) $o->src);
    if ($i === NULL) {
      return FALSE;
    }

    $tag = $images[$i]['tag'];
    // Untouched since our last write: put back the exact original bytes.
    // Edited since: put back only the alt.
    $new = ($o->written_tag !== NULL && $tag === $o->written_tag && $o->original_tag !== NULL)
      ? (string) $o->original_tag
      : HtmlImages::setAlt($tag, $original);
    $item->set($prop, HtmlImages::replaceAt($html, $images[$i]['offset'], $tag, $new));
    return TRUE;
  }

  /**
   * Puts a restored image back in the open list of the last scan.
   *
   * @param object $o
   *   Row of the originals table.
   */
  protected function markItemRestored(object $o): void {
    $hasAlt = (int) $o->alt_existed;
    $this->database->update(self::T_ITEMS)
      ->fields([
        'status' => '',
        'has_alt' => $hasAlt,
        'current_alt' => $hasAlt ? (string) $o->original_alt : NULL,
      ])
      ->condition('entity_type', $o->entity_type)
      ->condition('entity_id', (int) $o->entity_id)
      ->condition('langcode', $o->langcode)
      ->condition('field', $o->field)
      ->condition('img_index', (int) $o->img_index)
      ->execute();
  }

  /**
   * Deletes Undo copies.
   *
   * @param int[] $ids
   *   Row IDs of the originals table.
   */
  protected function deleteOriginals(array $ids): void {
    $ids = array_map('intval', $ids);
    if ($ids) {
      $this->database->delete(self::T_ORIG)->condition('id', $ids, 'IN')->execute();
    }
  }

  /**
   * Marks Undo copies that could not be restored.
   *
   * @param int[] $ids
   *   Row IDs of the originals table.
   */
  protected function markUndoFailed(array $ids): void {
    $ids = array_map('intval', $ids);
    if ($ids) {
      $this->database->update(self::T_ORIG)
        ->fields(['undo_failed' => 1])
        ->condition('id', $ids, 'IN')
        ->execute();
    }
  }

  /**
   * Forgets everything about a deleted entity.
   *
   * @param string $entityType
   *   Entity type ID.
   * @param int $id
   *   Entity ID.
   */
  public function forgetEntity(string $entityType, int $id): void {
    foreach ([self::T_ITEMS, self::T_ORIG] as $table) {
      $this->database->delete($table)
        ->condition('entity_type', $entityType)
        ->condition('entity_id', $id)
        ->execute();
    }
  }

}
