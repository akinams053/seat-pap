<?php

namespace Seat\Kassie\Calendar\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Seat\Eveapi\Models\RefreshToken;
use Seat\Services\Contracts\EsiClient;
use Seat\Services\Contracts\EsiResponse;
use Throwable;
use UnexpectedValueException;

/** One FC and one Eseye client per preview or confirmation. */
final class PapFleet
{
    public function __construct(private EsiClient $client, private RefreshToken $token)
    {
        $client->setAuthentication($token);
        $client->setCompatibilityDate('2026-05-19');
    }

    public function currentId(): int
    {
        $response = $this->request('get', '/characters/{character_id}/fleet/', [
            'character_id' => $this->token->character_id,
        ]);
        $info = $response->getBody();
        $id = $info->fleet_id ?? null;
        if (!is_int($id) || $id <= 0) {
            throw new UnexpectedValueException('Invalid fleet ID');
        }

        if (($info->fleet_boss_id ?? null) !== (int) $this->token->character_id) {
            throw new UnexpectedValueException('FC is not fleet boss', 403);
        }

        return $id;
    }

    /** @return Collection<int, object> Members keyed by character ID. */
    public function members(int $fleetId): Collection
    {
        $body = $this->request('get', '/fleets/{fleet_id}/members/', ['fleet_id' => $fleetId])->getBody();
        if (!is_array($body) || !$body) {
            throw new UnexpectedValueException('Invalid fleet roster');
        }

        $members = collect();
        foreach ($body as $member) {
            if (!is_int($member->character_id ?? null) || $member->character_id <= 0
                || !is_int($member->ship_type_id ?? null)
                || (isset($member->solar_system_id) && !is_int($member->solar_system_id))
                || !is_string($member->join_time ?? null) || trim($member->join_time) === '') {
                throw new UnexpectedValueException('Invalid fleet member');
            }
            $member = clone $member;
            $member->join_time = carbon($member->join_time)->toDateTimeString();
            $members->put($member->character_id, $member);
        }

        return $members;
    }

    public function canWriteMotd(): bool
    {
        return $this->token->hasScope('esi-fleets.write_fleet.v1');
    }

    public function setMotd(int $fleetId, string $motd): void
    {
        $this->request('put', '/fleets/{fleet_id}/', ['fleet_id' => $fleetId], ['motd' => $motd]);
    }

    private function request(string $method, string $path, array $params, array $body = []): EsiResponse
    {
        $this->client->setQueryString([]);
        $this->client->setBody($body);
        try {
            $response = $this->client->invoke($method, $path, $params);
        } finally {
            // SSO may rotate the token even if the subsequent ESI request fails.
            $this->persistRefresh();
        }

        if ($response->getStatusCode() !== ($method === 'put' ? 204 : 200)) {
            throw new UnexpectedValueException('Unexpected ESI status', $response->getStatusCode());
        }

        return $response;
    }

    private function persistRefresh(): void
    {
        try {
            if (!$this->client->isAuthenticated()) {
                return;
            }
            $auth = $this->client->getAuthentication();
            $access = $auth->getAccessToken();
            if ($access === '' || $access === $this->token->getRawOriginal('token')) {
                return;
            }

            // A worker or a new login may have already replaced this credential.
            $values = [
                'token' => $access,
                'refresh_token' => $auth->getRefreshToken() ?: $this->token->getRefreshToken(),
                'expires_on' => $auth->getExpiresOn(),
            ];
            $updated = RefreshToken::whereKey($this->token->getKey())
                ->where('refresh_token', $this->token->getRawOriginal('refresh_token'))
                ->where('expires_on', $this->token->getRawOriginal('expires_on'))
                ->update($values);
            if ($updated) {
                $this->token->fill($values)->syncOriginal();
            }
        } catch (Throwable $e) {
            Log::warning('PAP: could not persist refreshed FC token', ['exception' => $e::class]);
        }
    }
}
