<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Passkeys\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Sunmingyang\FilamentKit\Passkeys\PasskeyGuardResolver;
use Webauthn\CredentialRecord;

class MultiGuardStorePasskey extends StorePasskey
{
    protected function ensureCredentialIsUnique(CredentialRecord $source): void
    {
        $credentialId = Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId);

        $this->assertCredentialIdUniqueAcrossTables($credentialId);
    }

    public function createPasskey(PasskeyUser $user, string $name, CredentialRecord $source): Passkey
    {
        $credentialId = Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId);
        $this->assertCredentialIdUniqueAcrossTables($credentialId, $user instanceof Model ? $user->getConnectionName() : null);

        $relation = $user->passkeys();
        $related = $relation->getRelated();
        $table = $related->getTable();
        $connection = $related->getConnectionName();

        $attributes = [
            'name' => $name,
            'credential_id' => $credentialId,
            'credential' => json_decode(WebAuthn::toJson($source), true, flags: JSON_THROW_ON_ERROR),
        ];

        $expectedMorph = null;
        if (PasskeyGuardResolver::tableHasColumn($table, 'user_type', $connection)) {
            $expectedMorph = $user instanceof Model ? $user->getMorphClass() : $user::class;
            $attributes['user_type'] = $expectedMorph;
        }

        $expectedGuard = null;
        if (PasskeyGuardResolver::tableHasColumn($table, 'guard_name', $connection)) {
            $expectedGuard = method_exists($user, 'passkeyGuardName')
                ? (string) $user->passkeyGuardName()
                : PasskeyGuardResolver::resolveGuardForUser($user);
            $attributes['guard_name'] = $expectedGuard;
        }

        try {
            /** @var Passkey $passkey */
            $passkey = $relation->create($attributes);
        } catch (QueryException $e) {
            if ($this->isUniqueConstraintViolation($e)) {
                throw InvalidPasskeyException::make(__('Unable to register this passkey.'));
            }

            throw $e;
        }

        $missingFillable = [];
        if ($expectedMorph !== null && $passkey->getAttribute('user_type') !== $expectedMorph) {
            $missingFillable['user_type'] = $expectedMorph;
        }
        if ($expectedGuard !== null && $passkey->getAttribute('guard_name') !== $expectedGuard) {
            $missingFillable['guard_name'] = $expectedGuard;
        }

        if ($missingFillable !== []) {
            $passkey->forceFill($missingFillable)->save();
        }

        return $passkey;
    }

    private function assertCredentialIdUniqueAcrossTables(string $credentialId, ?string $connection = null): void
    {
        if (trim($credentialId) === '') {
            throw InvalidPasskeyException::make(__('Unable to register this passkey.'));
        }

        if (Passkeys::passkeyModel()::where('credential_id', $credentialId)->exists()) {
            throw InvalidPasskeyException::make(__('Unable to register this passkey.'));
        }

        foreach (PasskeyGuardResolver::allConfiguredTables() as $table) {
            try {
                if (! Schema::connection($connection)->hasTable($table)) {
                    continue;
                }

                if (DB::connection($connection)->table($table)->where('credential_id', $credentialId)->exists()) {
                    throw InvalidPasskeyException::make(__('Unable to register this passkey.'));
                }
            } catch (InvalidPasskeyException $e) {
                throw $e;
            } catch (\Throwable) {
                continue;
            }
        }
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        if (in_array($sqlState, ['23000', '23505'], true)) {
            return true;
        }

        $msg = strtolower($e->getMessage());

        return str_contains($msg, 'unique') || str_contains($msg, 'duplicate');
    }
}
