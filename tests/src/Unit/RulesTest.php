<?php

declare(strict_types=1);

namespace Drupal\Tests\alt_text_fixer\Unit;

use Drupal\alt_text_fixer\Evaluator;
use Drupal\alt_text_fixer\HtmlImages;
use Drupal\alt_text_fixer\Rules;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the pure alt text logic: rules, evaluator and HTML handling.
 *
 * Ported from the Lycorax Alt Text Fixer WordPress and Joomla test suites so
 * the three agree. These classes have no Drupal dependency, so a plain
 * PHPUnit TestCase is enough.
 *
 * @group alt_text_fixer
 */
#[Group('alt_text_fixer')]
final class RulesTest extends TestCase {

  /**
   * Asserts that two values are identical.
   */
  private function check(string $name, mixed $expected, mixed $actual): void {
    $this->assertSame($expected, $actual, $name);
  }

  /**
   * Asserts that a list contains a value.
   */
  private function has(string $name, string $needle, array $list): void {
    $this->assertContains($needle, $list, $name);
  }

  /**
   * Asserts that a list does not contain a value.
   */
  private function hasNot(string $name, string $needle, array $list): void {
    $this->assertNotContains($needle, $list, $name);
  }

  /**
   * Issues.
   */
  public function testIssues(): void {
    $this->check('missing empty', ['missing'], Rules::altIssues(''));
    $this->check('missing spaces', ['missing'], Rules::altIssues("  \n "));
    $this->check('missing tags only', ['missing'], Rules::altIssues('<span></span>'));

    foreach (['image', 'Photo', 'produit', 'صورة', 'منتج', 'IMG_1234'] as $a) {
      $this->has("generic $a", 'generic', Rules::altIssues($a));
    }

    $this->has('filename DSC', 'filename', Rules::altIssues('DSC_0042.jpg'));
    $this->has('filename underscores', 'filename', Rules::altIssues('red_shoe_front'));
    $this->has('alt copied from file', 'filename', Rules::altIssues('Mothman Front', '', [], 'public://2026-12/Mothman_Front.avif'));
    $this->check('good EN alt', [], Rules::altIssues('Red leather sneakers, side view', 'Sneakers', [
      'other' => 3,
    ], 'shoe.jpg'));
    $this->check('good AR alt', [], Rules::altIssues('حذاء جلدي أحمر، منظر جانبي'));
    $this->check('good FR alt', [], Rules::altIssues('Théière marocaine en argent, vue de face'));

    $out = Rules::altIssues('Blue Mug', 'Blue mug', ['blue mug' => 4]);
    $this->has('duplicate', 'duplicate', $out);
    $this->has('title_only', 'title_only', $out);
    $this->hasNot('title_only needs duplicates', 'title_only', Rules::altIssues('Blue Mug', 'Blue mug', []));
    $this->has('too long', 'too_long', Rules::altIssues(str_repeat('word ', 30)));
    $this->has('prefix EN', 'redundant_prefix', Rules::altIssues('Image of a red bike on a hill'));
    $this->has('prefix FR', 'redundant_prefix', Rules::altIssues('Photo de la plage de Taghazout'));
    $this->has('prefix AR', 'redundant_prefix', Rules::altIssues('صورة لـ حذاء رياضي أبيض'));
    $this->check('entities decoded', 'Tom & Jerry mug', Rules::clean('Tom &amp; Jerry <b>mug</b>'));
  }

  /**
   * Language.
   */
  public function testLanguage(): void {
    $this->check('norm fr-FR', 'fr', Rules::normLang('fr-FR'));
    $this->check('norm ar-AA', 'ar', Rules::normLang('ar-AA'));
    $this->check('norm en-GB', 'en', Rules::normLang('en-GB'));
    $this->check('norm de-DE', NULL, Rules::normLang('de-DE'));
    $this->check('norm empty', NULL, Rules::normLang(''));

    $arTitles = array_fill(0, 5, 'حذاء رياضي جلدي للرجال');
    $this->check('override wins', 'fr', Rules::detectLang('fr', 'ar-AA', $arTitles)['lang']);
    $this->check('override forced', TRUE, Rules::detectLang('fr', 'ar-AA', $arTitles)['forced']);
    $this->check('locale fr', 'fr', Rules::detectLang('auto', 'fr-FR', $arTitles)['lang']);
    $this->check('arabic titles beat en-GB', 'ar', Rules::detectLang('auto', 'en-GB', $arTitles)['lang']);
    $this->check('en default', 'en', Rules::detectLang('auto', 'en-GB', ['Blue shirt'])['lang']);
    $this->check('unsupported locale', 'en', Rules::detectLang('auto', 'de-DE', [])['lang']);

    $this->check('alt lang AR title on FR site', 'ar', Rules::altLangFor('قميص قطني أزرق', 'fr'));
    $this->check('alt lang FR title on AR site', 'fr', Rules::altLangFor('Chemise en lin pour homme', 'ar'));
    $this->check('alt lang EN title on AR site', 'en', Rules::altLangFor('Linen shirt', 'ar'));
    $this->check('alt lang Latin title on FR site', 'fr', Rules::altLangFor('Blue shirt', 'fr'));
    $this->check('alt lang forced', 'fr', Rules::altLangFor('قميص قطني أزرق', 'fr', TRUE));

    $this->check('text lang AR', 'ar', Rules::textLang('زيت الأركان الطبيعي', 'fr'));
    $this->check('text lang FR words', 'fr', Rules::textLang('Robe en coton pour femme', 'en'));
    $this->check('text lang FR accent', 'fr', Rules::textLang('Théière marocaine', 'en'));
    $this->check('text lang EN', 'en', Rules::textLang('Tea set for two', 'fr'));
    $this->check('text lang no clue FR', 'fr', Rules::textLang('Babouche', 'fr'));
    $this->check('text lang no clue AR site', 'en', Rules::textLang('Babouche', 'ar'));
    $this->check('text lang bad fallback', 'en', Rules::textLang('12345', 'xx'));

    $mixed = Rules::detectLang('mixed', 'fr-FR', []);
    $this->check('mixed base', 'fr', $mixed['lang']);
    $this->check('mixed flag', TRUE, $mixed['mixed']);
    $this->check('mixed not forced', FALSE, $mixed['forced']);
    $this->check('mixed source', 'mixed', $mixed['source']);
    $this->check('auto keeps site lang', 'fr', Rules::altLangFor('Silver teapot for tea', 'fr'));
    $this->check('mixed follows name', 'en', Rules::altLangFor('Silver teapot for tea', 'fr', FALSE, TRUE));
    $this->check('forced beats mixed', 'fr', Rules::altLangFor('Silver teapot for tea', 'fr', TRUE, TRUE));
  }

  /**
   * Angles, cap, file names.
   */
  public function testAnglesCapFileNames(): void {
    $this->check('angle FR accent', 'BACK', Rules::angleFromFile('veste-arrière.jpg'));
    $this->check('angle FR cote', 'SIDE', Rules::angleFromFile('veste_cote.png'));
    $this->check('no angle in frontier', NULL, Rules::angleFromFile('frontier-landscape.jpg'));
    $this->check('angle stream uri', 'FRONT', Rules::angleFromFile('public://shop/balgha-front.webp'));

    $capped = Rules::cap(str_repeat('Handmade ', 20));
    $this->check('cap <= 125', TRUE, mb_strlen($capped) <= 125);
    $this->check('cap word boundary', TRUE, str_ends_with($capped, 'Handmade…'));
    $this->check('cap AR <= 125', TRUE, mb_strlen(Rules::cap(str_repeat('سجاد ', 40))) <= 125);

    foreach (['IMG_1234', 'DSC0042', 'WhatsApp Image 2026-10-01', 'Screenshot 2026', 'a1b2c3d4e5f6a7b8'] as $s) {
      $this->check("looks like filename $s", TRUE, Rules::looksLikeFilename($s));
    }

    $this->check('real words not filename', FALSE, Rules::looksLikeFilename('Blue ceramic vase'));

    foreach ([
      'images/2026/IMG_1234.jpg', 'IMG_1234-1.jpg', 'DSC_0042-300x200.JPG', 'DSCN0042.jpg', 'PXL_20261001_101010123.jpg',
      'WhatsApp-Image-2026-10-01-at-10.22.33.jpeg', 'WhatsApp Image 2026-10-01 at 10.22.33 (1).jpeg', 'IMG-20261001-WA0001.jpg',
      'Screenshot_2026-10-01-10-22-33.png', 'image-2.png', 'unnamed.jpg', '3f2a9c1e4b5d6a7f8e9d.webp',
      '5f1c2b3a-1234-4abc-9def-0123456789ab.jpg', 'public://2026-12/IMG_5521.jpg',
    ] as $f) {
      $this->check("camera $f", TRUE, Rules::isCameraFilename($f));
    }

    foreach (['berber-rug-red-front.jpg', 'tajine-plat-2.jpg', 'facade-decade.jpg', 'babouche-cuir.webp', ''] as $f) {
      $this->check("not camera $f", FALSE, Rules::isCameraFilename($f));
    }
  }

  /**
   * Suggestions.
   */
  public function testSuggestions(): void {
    $this->check('caption high', 'high', Rules::suggestMediaAlt([
      'caption' => 'Sunset over Essaouira harbour',
      'title' => 'IMG_1',
    ])['confidence']);
    $m = Rules::suggestMediaAlt(['title' => 'Team photo at the 2026 meetup', 'src' => 'IMG_5521.jpg']);
    $this->check('title medium', ['Team photo at the 2026 meetup', 'medium'], [$m['alt'], $m['confidence']]);
    $r = Rules::suggestMediaAlt(['title' => 'blue-ceramic-vase', 'src' => 'images/2026/blue-ceramic-vase.jpg']);
    $this->check('file words review', ['Blue ceramic vase', 'review'], [$r['alt'], $r['confidence']]);
    $this->check('camera no context manual', 'manual', Rules::suggestMediaAlt([
      'title' => 'IMG_5521',
      'src' => 'IMG_5521.jpg',
    ])['confidence']);
    $this->check('camera no context empty', '', Rules::suggestMediaAlt([
      'title' => 'IMG_5521',
      'src' => 'IMG_5521.jpg',
    ])['alt']);

    $s = Rules::suggestMediaAlt([
      'src' => 'riad-courtyard-detail.jpg',
      'title' => 'riad-courtyard-detail',
      'parent_title' => 'رياض في مراكش',
    ], 'ar');
    $this->check('AR uses parent title + AR angle, no Latin file words', 'رياض في مراكش - لقطة مقرّبة للتفاصيل', $s['alt']);
    $this->check('AR review', 'review', $s['confidence']);
    $this->check('AR no Latin letters', 0, preg_match('/[A-Za-z]/', $s['alt']));

    $s = Rules::suggestMediaAlt(['src' => 'IMG_3311.jpg', 'parent_title' => 'Riad à Marrakech'], 'fr');
    $this->check('FR parent + label', 'Riad à Marrakech - image 1', $s['alt']);
    $s = Rules::suggestMediaAlt(['src' => 'IMG_3311.jpg', 'parent_title' => 'Riad à Marrakech', 'position' => 3], 'en');
    $this->check('EN parent + position', 'Riad à Marrakech - image 3', $s['alt']);
    $s = Rules::suggestMediaAlt(['src' => 'IMG_3311.jpg', 'parent_title' => 'رياض في مراكش', 'position' => 2], 'ar');
    $this->check('AR parent + AR label', 'رياض في مراكش - صورة 2', $s['alt']);

    $this->check('single letters manual', 'manual', Rules::suggestMediaAlt([
      'src' => 'logo-a.png',
      'title' => 'logo-a',
    ])['confidence']);
    $this->check('two words review', 'review', Rules::suggestMediaAlt([
      'src' => 'red-cup.png',
      'title' => 'red-cup',
    ])['confidence']);

    // Heading rule.
    $html = '<h2>Our riads</h2><p>Text</p><h3 class="x">The <em>blue</em> courtyard</h3><figure><img src="images/2026/IMG_1.jpg" class="a"/></figure><h2>After</h2>';
    $this->check('heading before image', 'The blue courtyard', Rules::headingNear($html, ['<img src="images/2026/IMG_1.jpg" class="a"/>']));
    $this->check('heading needle absent', '', Rules::headingNear($html, ['nothing-here']));
    $this->check('heading only below', '', Rules::headingNear('<img src="a.jpg"/><h2>Below</h2>', ['<img src="a.jpg"/>']));
    $s = Rules::suggestMediaAlt([
      'src' => 'IMG_1234.jpg',
      'heading' => 'The blue courtyard',
      'parent_title' => 'Our riads',
    ], 'en');
    $this->check('heading beats parent', ['The blue courtyard', 'review'], [$s['alt'], $s['confidence']]);
    $s = Rules::suggestMediaAlt([
      'src' => 'IMG_1234.jpg',
      'heading' => 'The blue courtyard',
      'caption' => 'Fountain in the courtyard',
    ], 'en');
    $this->check('caption beats heading', ['Fountain in the courtyard', 'high'], [$s['alt'], $s['confidence']]);
    $s = Rules::suggestMediaAlt(['src' => 'IMG_1234.jpg', 'heading' => 'الفناء الأزرق'], 'ar');
    $this->check('AR heading', 'الفناء الأزرق', $s['alt']);

    $this->check('deterministic', Rules::suggestMediaAlt([
      'src' => 'tajine-detail.jpg',
      'parent_title' => 'Tajine en terre cuite',
    ], 'fr'), Rules::suggestMediaAlt(['src' => 'tajine-detail.jpg', 'parent_title' => 'Tajine en terre cuite'], 'fr'));
  }

  /**
   * Evaluator: what Fix all may touch.
   */
  public function testEvaluator(): void {
    $lang = ['lang' => 'en', 'forced' => FALSE];
    $e = Evaluator::evaluate([
      'alt' => NULL,
      'src' => 'IMG_1.jpg',
      'parent_title' => 'Our riads',
      'heading' => 'The blue courtyard',
    ], [], $lang);
    $this->check('no alt fixable', TRUE, $e['fixable']);
    $this->check('no alt suggestion', 'The blue courtyard', $e['suggestion']);
    $this->check('camera hint', TRUE, $e['camera']);
    $e = Evaluator::evaluate(['alt' => '', 'src' => 'vase.jpg', 'caption' => 'Blue vase'], [], $lang);
    $this->check('empty alt fixable', TRUE, $e['fixable']);
    $e = Evaluator::evaluate(['alt' => 'IMG_5521', 'src' => 'IMG_5521.jpg', 'parent_title' => 'Our riads'], [], $lang);
    $this->check('camera alt fixable', TRUE, $e['fixable']);
    $e = Evaluator::evaluate([
      'alt' => 'Image of a red bike on a hill',
      'src' => 'bike.jpg',
      'caption' => 'Red bike',
    ], [], $lang);
    $this->check('prefix not fixable (review by hand)', FALSE, $e['fixable']);
    $this->check('prefix still reported', ['redundant_prefix'], $e['issues']);
    $e = Evaluator::evaluate([
      'alt' => NULL,
      'src' => 'IMG_1.jpg',
      'decorative' => TRUE,
      'parent_title' => 'X page',
    ], [], $lang);
    $this->check('decorative never fixable', FALSE, $e['fixable']);
    $e = Evaluator::evaluate(['alt' => NULL, 'src' => 'IMG_1.jpg'], [], $lang);
    $this->check('no honest context not fixable', FALSE, $e['fixable']);
    $e = Evaluator::evaluate([
      'alt' => 'Handwoven Berber rug in red and cream',
      'src' => 'images/IMG_1234.webp',
    ], [], $lang);
    $this->check('good alt on camera file: no issue', [], $e['issues']);
    $this->check('good alt on camera file: hint', TRUE, $e['camera']);
    $this->check('good alt not fixable', FALSE, $e['fixable']);
    $e = Evaluator::evaluate([
      'alt' => NULL,
      'src' => 'teapot-back.jpg',
      'parent_title' => 'براد فضي',
    ], [], ['lang' => 'fr', 'forced' => FALSE]);
    $this->check('AR title on FR site gives AR alt', ['ar', 'براد فضي - منظر خلفي'], [$e['lang'], $e['suggestion']]);
    $e = Evaluator::evaluate([
      'alt' => NULL,
      'src' => 'teapot-back.jpg',
      'parent_title' => 'Silver teapot for tea',
    ], [], ['lang' => 'fr', 'forced' => FALSE, 'mixed' => TRUE]);
    $this->check('mixed EN title EN angle', ['en', 'Silver teapot for tea - back view'], [$e['lang'], $e['suggestion']]);
    $e = Evaluator::evaluate([
      'alt' => NULL,
      'src' => 'teapot-back.jpg',
      'parent_title' => 'Théière en argent',
    ], [], ['lang' => 'en', 'forced' => FALSE, 'mixed' => TRUE]);
    $this->check('mixed FR title FR angle', ['fr', 'Théière en argent - vue de dos'], [$e['lang'], $e['suggestion']]);
    $this->check('score', 75, Evaluator::score(4, 1));
    $this->check('score none', NULL, Evaluator::score(0, 0));
  }

  /**
   * HTML: find, set, exact undo.
   */
  public function testHtmlImages(): void {
    $html = '<p>Hi</p><img src="images/IMG_1.jpg" width="10"><p>x</p><img class="a" alt=\'DSC_0042\' src="images/b.jpg" title="Blue \'vase\' alt=x"/><img src=images/c.png alt>';
    $imgs = HtmlImages::find($html);
    $this->check('find count', 3, count($imgs));
    $this->check('find no alt', NULL, $imgs[0]['alt']);
    $this->check('find single-quoted alt', 'DSC_0042', $imgs[1]['alt']);
    $this->check('find title with alt= inside', "Blue 'vase' alt=x", $imgs[1]['title']);
    $this->check('find bare alt', '', $imgs[2]['alt']);
    $this->check('find unquoted src', 'images/c.png', $imgs[2]['src']);

    $t0 = HtmlImages::setAlt($imgs[0]['tag'], 'Café "Le Bleu" & co');
    $this->check('insert alt escaped', '<img alt="Café &quot;Le Bleu&quot; &amp; co" src="images/IMG_1.jpg" width="10">', $t0);
    $this->check('read back exact', 'Café "Le Bleu" & co', HtmlImages::find($t0)[0]['alt']);
    $t1 = HtmlImages::setAlt($imgs[1]['tag'], 'Blue vase');
    $this->check('replace alt, title untouched', '<img class="a" alt="Blue vase" src="images/b.jpg" title="Blue \'vase\' alt=x"/>', $t1);
    $this->check('remove alt', '<img src="images/IMG_1.jpg" width="10">', HtmlImages::setAlt($t0, NULL));
    $this->check('remove missing alt is no-op', $imgs[0]['tag'], HtmlImages::setAlt($imgs[0]['tag'], NULL));
    $ar = HtmlImages::setAlt('<img src="x.jpg">', 'بلغة جلدية تقليدية، منظر أمامي');
    $this->check('arabic alt round trip', 'بلغة جلدية تقليدية، منظر أمامي', HtmlImages::find($ar)[0]['alt']);

    // Simulated Fix then Undo on a whole body: bytes must come back identical.
    $article = $html;
    $written = [];

    foreach ([0 => 'Blue courtyard', 1 => 'Blue vase', 2 => 'Red cup'] as $i => $alt) {
      $cur         = HtmlImages::find($article);
      $loc         = HtmlImages::locate($cur, $i, $cur[$i]['src']);
      $new         = HtmlImages::setAlt($cur[$loc]['tag'], $alt);
      $written[$i] = [
        'orig' => $cur[$loc]['tag'],
        'new' => $new,
        'src' => $cur[$loc]['src'],
        'alt' => $cur[$loc]['alt'],
      ];
      $article     = HtmlImages::replaceAt($article, $cur[$loc]['offset'], $cur[$loc]['tag'], $new);
    }

    $this->check('fix changed article', TRUE, $article !== $html);
    $this->check('fix kept text around', TRUE, str_starts_with($article, '<p>Hi</p><img') && str_contains($article, '<p>x</p>'));

    foreach ($written as $i => $w) {
      $cur = HtmlImages::find($article);
      $loc = HtmlImages::locate($cur, $i, $w['src']);
      $tag = $cur[$loc]['tag'];
      $new = $tag === $w['new'] ? $w['orig'] : HtmlImages::setAlt($tag, $w['alt']);
      $article = HtmlImages::replaceAt($article, $cur[$loc]['offset'], $tag, $new);
    }

    $this->check('undo restores exact bytes', $html, $article);

    // Undo after the owner edited the tag: only the alt goes back.
    $edited = str_replace('width="10"', 'width="20"', HtmlImages::setAlt('<img src="a.jpg" width="10">', 'New'));
    $this->check('undo after manual edit removes alt only', '<img src="a.jpg" width="20">', HtmlImages::setAlt($edited, NULL));

    // Figcaption.
    $fig = '<figure><img src="a.jpg"><figcaption>Fountain <b>in</b> the riad</figcaption></figure><img src="b.jpg">';
    $fi  = HtmlImages::find($fig);
    $this->check('figcaption', 'Fountain in the riad', HtmlImages::figcaption($fig, $fi[0]['offset']));
    $this->check('no figcaption outside figure', '', HtmlImages::figcaption($fig, $fi[1]['offset']));
    $this->check('decorative role', TRUE, HtmlImages::find('<img src="a.jpg" role="presentation">')[0]['decorative']);
    $this->check('decorative aria', TRUE, HtmlImages::find('<img src="a.jpg" aria-hidden="true">')[0]['decorative']);
    $this->check('locate moved image', 1, HtmlImages::locate(HtmlImages::find('<img src="n.jpg"><img src="a.jpg">'), 0, 'a.jpg'));
    $this->check('locate gone', NULL, HtmlImages::locate(HtmlImages::find('<img src="n.jpg">'), 0, 'a.jpg'));
  }

}
