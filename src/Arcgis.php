<?php

namespace Drupal\content_doctor;

/**
 * Recognizes direct public ArcGIS viewers without resolving remote URLs.
 */
final class Arcgis {

  /**
   * Recognizes ArcGIS Online hostnames, including organization subdomains.
   */
  public static function accepts(string $url): bool {
    return (bool) preg_match('@^https://(?:[a-z0-9-]+\.)*arcgis\.com/@i', $url);
  }

  /**
   * Identifies ArcGIS Online URLs for routing to the native matcher only.
   */
  public static function isOnline(string $url): bool {
    $host = rtrim(strtolower(parse_url($url, PHP_URL_HOST) ?: ''), '.');
    return $host === 'arcgis.com' || str_ends_with($host, '.arcgis.com');
  }

  /**
   * Matches one unambiguous map ID on a known viewer path.
   */
  public static function map(string $url): ?string {
    return self::item($url, 'webmap', [
      '/apps/mapviewer/index.html',
      '/home/webmap/viewer.html',
      '/apps/embed/index.html',
    ]);
  }

  /**
   * Matches one unambiguous scene ID on the native Scene Viewer path.
   */
  public static function scene(string $url): ?string {
    return self::item($url, 'webscene', ['/home/webscene/viewer.html']);
  }

  /**
   * Finds a native item without normalizing or navigating to the destination.
   */
  private static function item(string $url, string $key, array $paths): ?string {
    if (!self::accepts($url) || str_contains($url, '#')
      || !in_array(strtolower(parse_url($url, PHP_URL_PATH) ?: ''), $paths, TRUE)) {
      return NULL;
    }
    $query = parse_url($url, PHP_URL_QUERY) ?: '';
    // Require one literal key. Duplicate or nested values are ambiguous.
    if (!preg_match('/(?:^|&)' . $key . '=([0-9a-f]{32})(?:&|$)/D', $query, $match)
      || preg_match_all('/(?:^|[&;])' . $key . '(?:=|\[)/i', rawurldecode($query)) !== 1) {
      return NULL;
    }
    return $match[1];
  }

  /**
   * Returns a geographic extent only for the selected map and valid bounds.
   */
  public static function extent(string $url, string $id): string {
    if (self::map($url) !== $id) {
      return '';
    }
    parse_str(parse_url($url, PHP_URL_QUERY) ?: '', $params);
    if (!is_string($params['extent'] ?? NULL)) {
      return '';
    }
    $values = array_map('trim', explode(',', $params['extent']));
    if (count($values) !== 4 || count(array_filter($values, 'is_numeric')) !== 4) {
      return '';
    }
    [$w, $s, $e, $n] = array_map('floatval', $values);
    return $w >= -180 && $e <= 180 && $s >= -90 && $n <= 90 && $w < $e && $s < $n
      ? implode(',', [$w, $s, $e, $n])
      : '';
  }

}
