<?php

declare(strict_types=1);

namespace Kreait\Firebase\Auth\ActionCodeSettings;

use GuzzleHttp\Psr7\Utils;
use Kreait\Firebase\Auth\ActionCodeSettings;
use Kreait\Firebase\Exception\InvalidArgumentException;
use Psr\Http\Message\UriInterface;
use Stringable;

use function array_filter;
use function is_bool;
use function is_string;
use function strtolower;

/**
 * @internal
 */
final class ValidatedActionCodeSettings implements ActionCodeSettings
{
    private ?UriInterface $continueUrl = null;

    private ?bool $canHandleCodeInApp = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $androidPackageName = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $androidMinimumVersion = null;

    private ?bool $androidInstallApp = null;

    /**
     * @var non-empty-string|null
     */
    private ?string $iOSBundleId = null;

    private function __construct()
    {
    }

    public static function empty(): self
    {
        return new self();
    }

    /**
     * @param array<non-empty-string, mixed> $settings
     */
    public static function fromArray(array $settings): self
    {
        $instance = new self();

        $settings = array_filter($settings, static fn(mixed $value): bool => $value !== null);

        foreach ($settings as $key => $value) {
            match (strtolower($key)) {
                'continueurl', 'url' => $instance->continueUrl = Utils::uriFor(self::ensureNonEmptyString($value)),
                'handlecodeinapp' => $instance->canHandleCodeInApp = (bool) $value,
                'androidpackagename' => $instance->androidPackageName = self::ensureNonEmptyString($value),
                'androidminimumversion' => $instance->androidMinimumVersion = self::ensureNonEmptyString($value),
                'androidinstallapp' => $instance->androidInstallApp = (bool) $value,
                'iosbundleid' => $instance->iOSBundleId = self::ensureNonEmptyString($value),
                default => throw new InvalidArgumentException("Unsupported action code setting '{$key}'"),
            };
        }

        return $instance;
    }

    /**
     * @return array<non-empty-string, bool|non-empty-string>
     */
    public function toArray(): array
    {
        $continueUrl = $this->continueUrl instanceof UriInterface ? (string) $this->continueUrl : null;

        return array_filter([
            'continueUrl' => $continueUrl,
            'canHandleCodeInApp' => $this->canHandleCodeInApp,
            'androidPackageName' => $this->androidPackageName,
            'androidMinimumVersion' => $this->androidMinimumVersion,
            'androidInstallApp' => $this->androidInstallApp,
            'iOSBundleId' => $this->iOSBundleId,
        ], static fn(string|bool|null $value): bool => is_bool($value) || (is_string($value) && $value !== ''));
    }

    /**
     * @return non-empty-string
     */
    private static function ensureNonEmptyString(mixed $value): string
    {
        if ($value instanceof Stringable) {
            $value = (string) $value;
        }

        if (!is_string($value) || $value === '') {
            throw new InvalidArgumentException('A non-empty string is required');
        }

        return $value;
    }
}
