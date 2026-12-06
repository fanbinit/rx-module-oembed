<?php

namespace Rhymix\Modules\Oembed\Models;

use Rhymix\Framework\Cache;

class Registry
{
  private const PROVIDERS_DIR = __DIR__ . '/../providers';
  private const CACHE_KEY = 'oembed:registry:providers';
  public const ASSETS_CACHE_KEY = 'oembed:registry:embed_assets';
  public const CACHE_TTL = 3600;

  /** @var array<string, Provider>|null */
  private static ?array $providers = null;

  /**
   * Try to match the given URL against any registered (and enabled) provider.
   * Returns the matching provider plus its match data, or null on miss.
   *
   * @return array{provider: Provider, match: array{pattern: string, captures: array<string,string>, url: string}}|null
   */
  public static function match(string $url): ?array
  {
    foreach (self::getProviders() as $provider) {
      $matchData = $provider->match($url);
      if ($matchData !== null) {
        return ['provider' => $provider, 'match' => $matchData];
      }
    }
    return null;
  }

  /**
   * Return registered providers keyed by class basename (e.g. 'Youtube').
   *
   * paste 시점에는 비활성화된 provider 를 제외해야 하지만, 어드민 화면은
   * 운영자가 비활성화된 항목을 다시 켤 수 있어야 하므로 전체 목록이
   * 필요하다. 두 호출 의도를 단일 인자로 분기한다.
   *
   * @return array<string, Provider>
   */
  public static function getProviders(bool $onlyEnabled = true): array
  {
    if (self::$providers === null) {
      self::$providers = self::loadProviders();
    }
    return $onlyEnabled ? self::filterEnabled(self::$providers) : self::$providers;
  }

  /**
   * Force re-scan of the providers directory.
   */
  public static function flush(): void
  {
    self::$providers = null;
    Cache::delete(self::CACHE_KEY . ':' . self::cacheVersion());
    Cache::delete(self::ASSETS_CACHE_KEY . ':' . self::cacheVersion());
  }

  /**
   * @return array<string, Provider>
   */
  private static function loadProviders(): array
  {
    $cacheKey = self::CACHE_KEY . ':' . self::cacheVersion();
    $cached = Cache::get($cacheKey);
    $classes = is_array($cached) ? $cached : self::scanProviderClasses();
    if (!is_array($cached)) {
      Cache::set($cacheKey, $classes, self::CACHE_TTL);
    }

    $providers = [];
    foreach ($classes as $class) {
      if (class_exists($class)) {
        $instance = new $class();
        if ($instance instanceof Provider) {
          $providers[self::shortName($class)] = $instance;
        }
      }
    }
    return $providers;
  }

  /**
   * @return list<class-string>
   */
  private static function scanProviderClasses(): array
  {
    $files = glob(self::PROVIDERS_DIR . '/*.php') ?: [];
    $classes = [];
    foreach ($files as $file) {
      $name = basename($file, '.php');
      $classes[] = 'Rhymix\\Modules\\Oembed\\Providers\\' . $name;
    }
    return $classes;
  }

  /**
   * providers 디렉터리의 mtime — 파일이 추가·삭제·교체(git checkout 은 지우고 새로 만든다)될 때 바뀐다.
   * 글 보기마다 불리므로 파일별 stat 대신 디렉터리 stat 한 번으로 끝낸다.
   * 자리에서 덮어쓴 편집은 잡지 못하므로 그때는 flush() 나 TTL 로 반영된다.
   */
  public static function cacheVersion(): int
  {
    return filemtime(self::PROVIDERS_DIR) ?: 0;
  }

  /**
   * 화이트리스트 모델: enabled_providers 에 명시적으로 들어 있는 것만
   * 통과시킨다. providers/ 에 새 파일이 떨어져도 운영자가 어드민에서
   * 직접 활성화하지 않으면 paste 매칭 대상에서 제외 — 신규 provider
   * 가 자동 활성화되는 보안 위험을 막는다.
   *
   * @param array<string, Provider> $providers
   * @return array<string, Provider>
   */
  private static function filterEnabled(array $providers): array
  {
    $config = Config::getConfig();
    $enabled = is_array($config->enabled_providers ?? null) ? $config->enabled_providers : [];
    if (!$enabled) {
      return [];
    }
    return array_filter($providers, static fn(string $key) => in_array($key, $enabled, true), ARRAY_FILTER_USE_KEY);
  }

  private static function shortName(string $fqcn): string
  {
    $pos = strrpos($fqcn, '\\');
    return $pos === false ? $fqcn : substr($fqcn, $pos + 1);
  }
}
