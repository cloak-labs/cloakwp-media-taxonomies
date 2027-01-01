<?php

declare(strict_types=1);

namespace CloakWP\MediaTaxonomies\Tests;

use CloakWP\MediaTaxonomies\Core\Config;
use CloakWP\MediaTaxonomies\Core\Support\TermAssigner;
use CloakWP\MediaTaxonomies\Plugin\Admin\AttachmentDetails;
use CloakWP\MediaTaxonomies\Plugin\Assets;
use PHPUnit\Framework\TestCase;
use WP_Post;

/**
 * Modal assignment must not POST attachments[ID][{taxonomy}] — core treats that
 * as slugs and will insert terms named "4"/"5" or clear a REST/ID save.
 */
final class AttachmentDetailsCompatTest extends TestCase
{
  private AttachmentDetails $details;

  protected function setUp(): void
  {
    WpStubs::reset();
    WpStubs::$caps = [
      'assign_media_categories' => true,
      'edit_post:585' => true,
    ];
    WpStubs::$taxonomies['category_media'] = (object) [
      'labels' => (object) [
        'name' => 'Media Categories',
        'singular_name' => 'Media Category',
        'all_items' => 'All media categories',
      ],
    ];
    WpStubs::$objectTerms[585] = [
      (object) ['term_id' => 5, 'slug' => 'design-renderings', 'name' => 'Design Renderings'],
    ];
    WpStubs::$existingSlugs = [
      'design-renderings' => true,
    ];

    $config = Config::defaults();
    $taxonomy = $config->taxonomies[0];
    $this->details = new AttachmentDetails(
      $config,
      [$taxonomy->slug => new TermAssigner($taxonomy)],
      new Assets($config, '/tmp/media-taxonomies.php'),
    );
  }

  public function testModalHtmlDoesNotEmitTaxonomyKeyCoreWouldTreatAsSlugs(): void
  {
    $fields = $this->details->fieldsToEdit([], new WP_Post(585));
    $html = (string) ($fields['category_media']['html'] ?? '');

    $this->assertNotSame('', $html);
    $this->assertStringContainsString('media-categories-checklist-wrap', $html);
    $this->assertStringContainsString('data-attachment-id="585"', $html);
    $this->assertStringContainsString('data-taxonomy="category_media"', $html);
    $this->assertStringNotContainsString(
      'name="attachments[585][category_media]"',
      $html,
      'Core save-attachment-compat would persist this as slugs, not term IDs.',
    );
    $this->assertFalse($fields['category_media']['show_in_edit']);
    $this->assertTrue($fields['category_media']['show_in_modal']);
  }

  public function testChecklistUsesPrimedRelationshipsIncludingEmptyResults(): void
  {
    WpStubs::$termCache[585]['category_media'] = [(object) ['term_id' => '5']];
    $this->details->fieldsToEdit([], new WP_Post(585));
    $this->assertSame([5], WpStubs::$selectedTerms[585]['category_media']);

    WpStubs::$termCache[585]['category_media'] = [];
    $this->details->fieldsToEdit([], new WP_Post(585));
    $this->assertSame([], WpStubs::$selectedTerms[585]['category_media']);
    $this->assertSame(0, WpStubs::$termQueries);
  }

  public function testColdChecklistStillQueriesTheAttachment(): void
  {
    $this->details->fieldsToEdit([], new WP_Post(585));
    $this->assertSame([5], WpStubs::$selectedTerms[585]['category_media']);
    $this->assertSame(1, WpStubs::$termQueries);
  }

  public function testParentDropdownIsSharedOnlyWithinTheSameMediaQuerySiteAndTermVersion(): void
  {
    WpStubs::$caps['manage_media_categories'] = true;
    WpStubs::$caps['edit_post:586'] = true;
    WpStubs::$mediaQuery = true;
    $first = $this->details->fieldsToEdit([], new WP_Post(585));
    $next = $this->details->fieldsToEdit([], new WP_Post(586));
    self::assertSame(1, WpStubs::$dropdowns);
    self::assertStringContainsString('<select>category_media</select>', $first['category_media']['html']);
    self::assertStringContainsString('<select>category_media</select>', $next['category_media']['html']);
    self::assertSame([5], WpStubs::$selectedTerms[585]['category_media']);
    self::assertSame([], WpStubs::$selectedTerms[586]['category_media']);

    WpStubs::$blogId = 2;
    $this->details->fieldsToEdit([], new WP_Post(586));
    WpStubs::$termVersion = 'b';
    $this->details->fieldsToEdit([], new WP_Post(586));
    WpStubs::$mediaQuery = false;
    $this->details->fieldsToEdit([], new WP_Post(586));
    self::assertSame(4, WpStubs::$dropdowns);
  }

  public function testCustomTermFiltersKeepPerAttachmentQueriesAndRendering(): void
  {
    WpStubs::$caps['manage_media_categories'] = true;
    WpStubs::$mediaQuery = true;
    WpStubs::$termCache[585]['category_media'] = [];
    $GLOBALS['wp_filter']['wp_get_object_terms'] = (object) ['callbacks' => [
      10 => [['function' => '_post_format_wp_get_object_terms'], ['function' => 'custom_terms']],
    ]];
    try {
      $this->details->fieldsToEdit([], new WP_Post(585));
      $this->details->fieldsToEdit([], new WP_Post(585));
      self::assertSame(2, WpStubs::$dropdowns);
      self::assertSame(2, WpStubs::$termQueries);
      self::assertSame([5], WpStubs::$selectedTerms[585]['category_media']);
    } finally {
      unset($GLOBALS['wp_filter']['wp_get_object_terms']);
    }
  }

  public function testFieldsToSaveIgnoresTaxonomySlugStrings(): void
  {
    $this->details->fieldsToSave(
      ['ID' => 585],
      ['category_media' => 'design-renderings'],
    );

    $this->assertSame([], WpStubs::$setCalls);
  }

  public function testFieldsToSaveHandlesClassicTaxInputIds(): void
  {
    $this->details->fieldsToSave(
      ['ID' => 585],
      ['tax_input' => ['category_media' => [5]]],
    );

    $this->assertCount(1, WpStubs::$setCalls);
    $this->assertSame([5], WpStubs::$setCalls[0]['terms']);
  }

  public function testCoreWouldInsertIdNamedTermsIfTaxonomyKeyHoldsNumericStrings(): void
  {
    $this->simulateCoreTaxonomyAssignment(['category_media' => '4,5']);
    $this->assertSame(['4', '5'], WpStubs::$insertedTermNames);
  }

  /**
   * @param array<string, mixed> $attachmentData
   */
  private function simulateCoreTaxonomyAssignment(array $attachmentData): void
  {
    foreach (['category_media'] as $taxonomy) {
      if (!isset($attachmentData[$taxonomy])) {
        continue;
      }

      $terms = array_map('trim', preg_split('/,+/', (string) $attachmentData[$taxonomy]) ?: []);
      foreach ($terms as $term) {
        if ($term === '' || is_int($term)) {
          continue;
        }
        if (isset(WpStubs::$existingSlugs[$term])) {
          continue;
        }
        WpStubs::$insertedTermNames[] = $term;
      }
    }
  }
}
