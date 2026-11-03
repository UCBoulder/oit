<?php

/**
 * @file
 * Deploy hooks for OIT.
 */

use Drupal\media\Entity\Media;
use Drupal\file\Entity\File;

/**
 * Dashboard taxonomy add.
 */
function oit_deploy_10000_dashtax(): void {
  $service_links = [
    'Buff Portal' => '21566',
    'Canvas' => '19026',
    'Classroom Capture' => '418',
    'Computing Labs' => '413',
    'Federated Identity Service' => '3174',
    'Google Workspace' => '10617',
    'Grouper' => '16743',
    'Identity Manager' => '1169',
    'Microsoft 365' => '12589',
    'MyCUInfo' => 'https://mycuinfo.colorado.edu',
    'OIT Data Centers' => '254',
    'Personal Capture' => '25106',
    'PlayPosit' => '21061',
    'Qualtrics' => '8615',
    'SensusAccess' => '16521',
    'Turnitin' => '2323',
    'UCB Guest Wireless' => '1010',
    'UCB Wireless' => '612',
    'VPN' => '573',
    'Voice Communications' => '1033',
    'VoiceThread' => '10101',
    'Wired Internet' => '737',
    'Zoom' => '15005',
    'eduroam Secure Wireless' => '15585',
    'iClicker' => '243',
    'Other' => '',
  ];

  foreach ($service_links as $service => $service_id) {
    $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->create([
      'vid' => 'service_dashboard_category',
      'name' => $service,
      'field_sa_dash_cat_node_id' => $service_id,
    ]);
    $term->save();
  }

}

/**
 * Update dash tax from current dashboard categories.
 */
function oit_deploy_10001_mapcats(): void {
  $dash_cat = [
  // Buff Portal.
    1 => 1269,
  // Canvas.
    2 => 1270,
  // Classroom Capture.
    3 => 1271,
  // Computing Labs.
    4 => 1272,
  // Eduroam Secure Wireless.
    28 => 1292,
  // Federated Identity Service.
    5 => 1273,
  // Google Workspace.
    6 => 1274,
  // Grouper.
    7 => 1275,
  // iClicker.
    8 => 1293,
  // Identity Manager.
    9 => 1276,
  // Kaltura Rich Media Streaming.
    10 => 1295,
  // Microsoft Office 365.
    11 => 1277,
  // MyCUInfo.
    12 => 1278,
  // OIT Data Centers.
    14 => 1279,
  // Personal Capture.
    15 => 1280,
  // PlayPosit.
    16 => 1281,
  // Proctorio.
    17 => 1296,
  // Qualtrics.
    18 => 1282,
  // SensusAccess.
    19 => 1283,
  // Sympa Email Lists.
    20 => 1297,
  // Turnitin.
    21 => 1284,
  // UCB Guest Wireless.
    27 => 1285,
  // UCB Wireless.
    13 => 1286,
  // VoiceThread.
    22 => 1289,
  // VPN.
    23 => 1287,
  // Wired Internet.
    26 => 1290,
  // Zoom.
    24 => 1291,
  // Other.
    25 => 1294,
  ];

  $query = \Drupal::database()->select('node__field_service_dashboard_category', 'fdc');
  $query->fields('fdc', ['entity_id', 'revision_id', 'delta', 'field_service_dashboard_category_value']);
  $result = $query->execute()->fetchAll();

  foreach ($result as $row) {
    $mysql_insert = \Drupal::database()->insert('node__field_service_alert_dash_cat');
    $mysql_insert->fields([
      'bundle' => 'service_alert',
      'deleted' => 0,
      'entity_id' => $row->entity_id,
      'revision_id' => $row->revision_id,
      'langcode' => 'en',
      'delta' => $row->delta,
      'field_service_alert_dash_cat_target_id' => $dash_cat[$row->field_service_dashboard_category_value],
    ]);
    $mysql_insert->execute();

    $mysql_insert = \Drupal::database()->insert('node_revision__field_service_alert_dash_cat');
    $mysql_insert->fields([
      'bundle' => 'service_alert',
      'deleted' => 0,
      'entity_id' => $row->entity_id,
      'revision_id' => $row->revision_id,
      'langcode' => 'en',
      'delta' => $row->delta,
      'field_service_alert_dash_cat_target_id' => $dash_cat[$row->field_service_dashboard_category_value],
    ]);
    $mysql_insert->execute();
  }

}

/**
 * Update dashboard category weights.
 */
function oit_deploy_10002_dashboard_weight(): void {
  $term_update = [
    1286 => 0,
    1290 => 1,
    1270 => 2,
    1291 => 3,
    1269 => 4,
    1276 => 5,
    1277 => 6,
    1274 => 7,
    1279 => 8,
  ];

  foreach ($term_update as $tid => $weight) {
    $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->load($tid);
    if ($term) {
      $term->set('field_weight', $weight);
      $term->save();
    }
  }
}

/**
 * Migrate hero images from field_news_front_image to field_media_hero_image.
 *
 * @param array<string, mixed> $sandbox
 *   The batch sandbox.
 *
 * @return \Drupal\Core\StringTranslation\TranslatableMarkup
 *   A message describing the result.
 */
function oit_deploy_10003_news_hero_media(&$sandbox) {
  if (!isset($sandbox['progress'])) {
    $sandbox['nids'] = array_values(
      \Drupal::entityQuery('node')
        ->condition('type', 'news')
        ->exists('field_news_front_image')
        ->accessCheck(FALSE)
        ->execute()
    );
    $sandbox['total'] = count($sandbox['nids']);
    $sandbox['progress'] = 0;
    $sandbox['migrated'] = 0;
  }

  $batch_size = 25;
  $nids = array_slice($sandbox['nids'], $sandbox['progress'], $batch_size);
  $node_storage = \Drupal::entityTypeManager()->getStorage('node');

  foreach ($nids as $nid) {
    $sandbox['progress']++;
    $node = $node_storage->load($nid);

    if (!$node || $node->get('field_news_front_image')->isEmpty()) {
      continue;
    }

    // Skip if already migrated.
    if ($node->hasField('field_media_hero_image') && !$node->get('field_media_hero_image')->isEmpty()) {
      continue;
    }

    $image_value = $node->get('field_news_front_image')->first()->getValue();
    $file = File::load($image_value['target_id']);

    if (!$file) {
      \Drupal::logger('oit')->warning('News node @nid: file @fid not found, skipping.', [
        '@nid' => $nid,
        '@fid' => $image_value['target_id'],
      ]);
      continue;
    }

    // Create media entity from the existing file.
    $media = Media::create([
      'bundle' => 'news_images',
      'name' => $node->getTitle(),
      'field_media_image_2' => [
        'target_id' => $file->id(),
        'alt' => $image_value['alt'] ?? $node->getTitle(),
        'title' => $image_value['title'] ?? '',
      ],
      'uid' => $node->getOwnerId(),
      'status' => 1,
    ]);
    $media->save();

    // Set the new media reference field.
    $node->set('field_media_hero_image', ['target_id' => $media->id()]);
    $node->set('field_sympa_send', 0);
    $node->save();

    $sandbox['migrated']++;
  }

  $sandbox['#finished'] = $sandbox['total'] > 0
    ? $sandbox['progress'] / $sandbox['total']
    : 1;

  return t('Migrated @count of @total news hero images to media entities.', [
    '@count' => $sandbox['migrated'],
    '@total' => $sandbox['total'],
  ]);
}

/**
 * Exclude nodes that redirect elsewhere from the XML sitemap.
 *
 * @return \Drupal\Core\StringTranslation\TranslatableMarkup
 *   A message describing the result.
 */
function oit_deploy_10004_sitemap_exclude_redirects() {
  $nids = [
    // Webforms redirecting to ServiceNow.
    27131,
    27141,
    27146,
    27156,
    27161,
    27166,
    32427,
    32428,
    32429,
    32430,
    32431,
    // Old aliases redirecting to newer pages already in the sitemap.
    1685,
    1771,
    8615,
    27346,
  ];

  $entity_manager = \Drupal::service('simple_sitemap.generator')->entityManager();
  foreach ($nids as $nid) {
    $entity_manager->setEntityInstanceSettings('node', (string) $nid, ['index' => FALSE]);
  }

  return t('Excluded @count redirecting nodes from the sitemap.', ['@count' => count($nids)]);
}

/**
 * Add quick links to the navigation-shortcut menu.
 *
 * Replaces the Shortcut module sets ahead of its removal from core in
 * Drupal 12. Menu link access checks hide links a user cannot reach, so a
 * single menu covers the old per-role shortcut sets. All links are nested
 * under a single "Shortcuts" parent item.
 */
function oit_deploy_10005_navigation_shortcut_links() {
  $menu_name = 'navigation-shortcut';
  if (!\Drupal::entityTypeManager()->getStorage('menu')->load($menu_name)) {
    return t('Menu @menu does not exist; import config first.', ['@menu' => $menu_name]);
  }

  $links = [
    // Content.
    ['Add content', '/node/add'],
    ['Add News', '/node/add/news'],
    ['Add Service Alert', '/node/add/service_alert'],
    ['Find content', '/admin/content'],
    ['Shentity list', '/shentity/list'],
    // Blocks.
    ['Block layout', '/admin/structure/block'],
    ['IT Service Center hours', '/admin/content/block/51'],
    ['Edit Collections block', '/admin/content/block/109'],
    // Menus.
    ['Menus', '/admin/structure/menu'],
    ['Main menu', '/admin/structure/menu/manage/main'],
    ['ODA main menu', '/admin/structure/menu/manage/oda-main-menu'],
    // Webforms.
    ['Webforms', '/admin/structure/webform'],
    ['Create webform', '/admin/structure/webform/add'],
    // Feeds and taxonomy.
    ['Feeds', '/admin/content/feed'],
    ['Feed types', '/admin/structure/feeds'],
    ['Taxonomy', '/admin/structure/taxonomy'],
    // System.
    ['Admin index', '/admin/index'],
    ['Asset Injector', '/admin/config/development/asset-injector'],
    ['Config changes', '/admin/config/development/configuration'],
    ['Cron', '/admin/config/system/cron'],
    ['Site information', '/admin/config/system/site-information'],
    ['Status report', '/admin/reports/status'],
  ];

  $storage = \Drupal::entityTypeManager()->getStorage('menu_link_content');
  $created = 0;

  // Top-level, non-clickable parent so Navigation renders the links as a
  // single expandable item instead of a long flat list.
  $parent_title = 'Shortcuts';
  $parents = $storage->loadByProperties([
    'menu_name' => $menu_name,
    'link.uri' => 'route:<nolink>',
    'title' => $parent_title,
  ]);
  $parent = reset($parents);
  if (!$parent) {
    $parent = $storage->create([
      'title' => $parent_title,
      'link' => ['uri' => 'route:<nolink>'],
      'menu_name' => $menu_name,
      'weight' => 0,
      'expanded' => TRUE,
    ]);
    $parent->save();
    $created++;
  }
  $parent_id = $parent->getPluginId();

  foreach ($links as $weight => [$title, $path]) {
    $uri = 'internal:' . $path;
    $existing = $storage->loadByProperties([
      'menu_name' => $menu_name,
      'link.uri' => $uri,
    ]);
    if ($existing) {
      continue;
    }
    $storage->create([
      'title' => $title,
      'link' => ['uri' => $uri],
      'menu_name' => $menu_name,
      'parent' => $parent_id,
      'weight' => $weight,
      'expanded' => FALSE,
    ])->save();
    $created++;
  }

  return t('Added @count links to the @menu menu.', [
    '@count' => $created,
    '@menu' => $menu_name,
  ]);
}
