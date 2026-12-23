<?php

declare(strict_types=1);

namespace App\Domain\Sources\Data;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * What a provider handed over when a user connected, before anything is saved: the long-lived
 * credential (Strava's refresh token, the Garmin Personal API key), the access token it bought and
 * the account it belongs to. Secrets never reach a dump or a log (__debugInfo).
 */
final readonly class Grant
{
    /**
     * @param  ?string  $externalAccountId  Strava's athlete id (digits) or Garmin's garmin_guid
     * @param  list<string>  $scopes
     */
    public function __construct(
        public ?string $externalAccountId,
        #[SensitiveParameter] public string $credential,
        #[SensitiveParameter] public ?string $accessToken = null,
        public ?CarbonImmutable $expiresAt = null,
        public ?CarbonImmutable $credentialExpiresAt = null,
        public array $scopes = [],
    ) {}

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'externalAccountId' => $this->externalAccountId,
            'credential' => '[hidden]',
            'accessToken' => $this->accessToken === null ? null : '[hidden]',
            'expiresAt' => $this->expiresAt?->toIso8601String(),
            'credentialExpiresAt' => $this->credentialExpiresAt?->toIso8601String(),
            'scopes' => $this->scopes,
        ];
    }
}
