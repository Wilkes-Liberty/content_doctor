<?php

namespace Drupal\content_doctor;

use Drupal\Component\Utility\Html;

/**
 * Inspects stored fragments locally, without running text filters or scripts.
 */
final class Markup {

  /**
   * Attributes that hold plain text for readers.
   */
  private const TEXT = ['abbr', 'alt', 'label', 'placeholder', 'summary', 'title'];

  /**
   * Attributes that link to, load or submit to a single URL.
   */
  private const URLS = ['action', 'data', 'formaction', 'href', 'poster', 'src', 'xlink:href'];

  /**
   * Elements and attributes that current HTML no longer supports.
   */
  private const OBSOLETE = [
    'elements' => [
      'acronym', 'applet', 'basefont', 'big', 'blink', 'center', 'dir', 'font', 'frame', 'frameset',
      'marquee', 'nobr', 'noframes', 'plaintext', 'strike', 'tt', 'xmp',
    ],
    'attributes' => [
      'align', 'bgcolor', 'cellpadding', 'cellspacing', 'frameborder', 'hspace', 'longdesc',
      'marginheight', 'marginwidth', 'noshade', 'nowrap', 'scrolling', 'valign', 'vspace',
    ],
  ];

  /**
   * Returns distinct observations. This detector is not an HTML sanitizer.
   *
   * @param string $html
   *   Stored text for a single field property.
   * @param \Drupal\content_doctor\Plugin\RuleInterface[] $rules
   *   Additional local inspections keyed by finding code.
   */
  public static function findings(string $html, array $rules = []): array {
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
      if ($tag === 'iframe' && trim($element->getAttribute('title')) === ''
        && trim($element->getAttribute('aria-label')) === '' && trim($element->getAttribute('aria-labelledby')) === '') {
        $codes['frame_label'] = TRUE;
      }
      if ($tag === 'applet') {
        $codes['object'] = TRUE;
      }
      if (in_array($tag, self::OBSOLETE['elements'], TRUE)) {
        $codes['deprecated'] = TRUE;
      }
      if ($tag === 'link' && stripos($element->getAttribute('rel'), 'stylesheet') !== FALSE) {
        $codes['style'] = TRUE;
      }
      if ($tag === 'img' && !$element->hasAttribute('alt')) {
        $codes['alternative'] = TRUE;
      }
      foreach ($element->attributes as $attribute) {
        $name = strtolower($attribute->name);
        if (in_array($name, self::OBSOLETE['attributes'], TRUE)) {
          $codes['deprecated'] = TRUE;
        }
        if (str_starts_with($name, 'on')) {
          $codes['event'] = TRUE;
        }
        if (in_array($name, ['style', 'srcdoc'], TRUE)) {
          $codes[$name] = TRUE;
        }
        $value = preg_replace('/[\x00-\x20]+/', '', $attribute->value);
        // Plain links do not load a resource merely by appearing on a page.
        $resource = in_array($name, ['src', 'poster'], TRUE) || ($name === 'data' && $tag === 'object')
          || ($name === 'href' && in_array($tag, ['link', 'image', 'use'], TRUE));
        if (($resource && preg_match('@^(?:https:)?//@i', $value))
          || ($name === 'srcset' && preg_match('@(?:^|,)\s*(?:https:)?//@i', $attribute->value))) {
          $codes['remote'] = TRUE;
        }
        if ($name === 'srcset' && preg_match('/(?:^|,)\s*(?:javascript|vbscript|data):/i', $attribute->value)) {
          $codes['scheme'] = TRUE;
        }
        // Descriptions such as alt="Data: 2024" are never followed as URLs.
        if (!in_array($name, self::TEXT, TRUE) && !str_starts_with($name, 'aria-')
          && preg_match('/^(?:javascript|vbscript|data):/i', $value)) {
          $codes['scheme'] = TRUE;
        }
        if ((in_array($name, self::URLS, TRUE) && stripos($value, 'http:') === 0)
          || ($name === 'srcset' && preg_match('/(?:^|,)\s*http:/i', $attribute->value))) {
          $codes['http'] = TRUE;
        }
      }
    }
    foreach ($rules as $code => $rule) {
      if ($rule->matches($document)) {
        $codes[$code] = TRUE;
      }
    }
    return array_keys($codes);
  }

  /**
   * Ranks review urgency, not confirmed security or accessibility impact.
   */
  public static function severity(string $code): string {
    return match ($code) {
      'script', 'processing', 'event', 'scheme', 'srcdoc', 'base' => 'high',
      'style', 'deprecated' => 'low',
      default => 'medium',
    };
  }

  /**
   * Keeps report and command filters aligned on multi-finding values.
   */
  public static function matches(array $codes, string $rule, string $severity, ?callable $priority = NULL): bool {
    $priority ??= self::severity(...);
    foreach ($codes as $code) {
      if (($rule === '' || $code === $rule) && ($severity === '' || $priority($code) === $severity)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Treats active content separately from editorial quality findings.
   */
  public static function hasCode(string $html): bool {
    return (bool) array_diff(self::findings($html), ['alternative', 'deprecated', 'http', 'remote']);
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
