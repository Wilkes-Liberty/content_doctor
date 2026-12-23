<?php

namespace Drupal\content_doctor;

use Drupal\Component\Utility\Html;

/**
 * Inspects stored fragments locally, without running text filters or scripts.
 */
final class Markup {

  /**
   * Returns distinct observations. This detector is not an HTML sanitizer.
   */
  public static function findings(string $html): array {
    $codes = [];
    if (str_contains($html, '<?')) {
      $codes['processing'] = TRUE;
    }
    if (!str_contains($html, '<')) {
      return [];
    }
    $document = Html::load($html);
    foreach ($document->getElementsByTagName('*') as $element) {
      $tag = strtolower($element->tagName);
      if (in_array($tag, ['script', 'style', 'object', 'embed', 'iframe', 'base'], TRUE)) {
        $codes[$tag] = TRUE;
      }
      if ($tag === 'link' && stripos($element->getAttribute('rel'), 'stylesheet') !== FALSE) {
        $codes['style'] = TRUE;
      }
      if ($tag === 'img' && !$element->hasAttribute('alt')) {
        $codes['alternative'] = TRUE;
      }
      foreach ($element->attributes as $attribute) {
        $name = strtolower($attribute->name);
        if (str_starts_with($name, 'on')) {
          $codes['event'] = TRUE;
        }
        if (in_array($name, ['style', 'srcdoc'], TRUE)) {
          $codes[$name] = TRUE;
        }
        $value = preg_replace('/[\x00-\x20]+/', '', $attribute->value);
        if (preg_match('/^(?:javascript|vbscript|data):/i', $value)) {
          $codes['scheme'] = TRUE;
        }
        if (in_array($name, ['src', 'href'], TRUE) && stripos($value, 'http:') === 0) {
          $codes['http'] = TRUE;
        }
      }
    }
    return array_keys($codes);
  }

  /**
   * Treats active content separately from editorial quality findings.
   */
  public static function hasCode(string $html): bool {
    return (bool) array_diff(self::findings($html), ['alternative', 'http']);
  }

  /**
   * Checks a reviewed replacement against one original formatted value.
   */
  public static function replacement(array $item, string $digest, string $clean): array {
    if (!hash_equals(hash('sha256', $item['value']), $digest)
      || self::hasCode($clean) || self::hasCode($item['summary'] ?? '')) {
      throw new \InvalidArgumentException('Review the current field, its summary and replacement before continuing.');
    }
    $item['value'] = $clean;
    return $item;
  }

  /**
   * Replaces one plain HTTPS frame in memory after checking its destination.
   *
   * The caller must approve the source before displaying or saving the link.
   */
  public static function extract(string $html): ?array {
    $document = Html::load($html);
    $frames = $document->getElementsByTagName('iframe');
    if ($frames->length !== 1) {
      return NULL;
    }
    $frame = $frames->item(0);
    $url = trim($frame->getAttribute('src'));
    if (str_starts_with($url, '//')) {
      $url = 'https:' . $url;
    }
    $parts = parse_url($url);
    if ($frame->hasAttribute('srcdoc') || strtolower($parts['scheme'] ?? '') !== 'https'
      || empty($parts['host']) || isset($parts['user']) || isset($parts['port'])
      || !filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\x00-\x20\\\\]/', $url)
      || preg_match('/(?:^|[?&#;])(?:token|access_token|apikey|api_key|key|signature|password|auth)=/i', rawurldecode($url))) {
      return NULL;
    }
    $link = $document->createElement('a');
    $link->setAttribute('href', $url);
    $anchor = $frame->getAttribute('id') ?: $frame->getAttribute('name');
    if ($anchor !== '') {
      $link->setAttribute('id', $anchor);
    }
    $link->appendChild($document->createTextNode((string) t('Open the original visualization')));
    $frame->parentNode->replaceChild($link, $frame);
    return ['source' => $url, 'html' => Html::serialize($document)];
  }

}
