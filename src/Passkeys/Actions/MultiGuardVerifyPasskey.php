<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Passkeys\Actions;

use Illuminate\Database\Eloquent\Model;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Sunmingyang\FilamentKit\Passkeys\Models\ScopedPasskey;
use Sunmingyang\FilamentKit\Passkeys\PasskeyGuardResolver;
use Webauthn\PublicKeyCredential;

class MultiGuardVerifyPasskey extends VerifyPasskey
{
    public function getPasskey(PublicKeyCredential $credential, bool $lock = false): Passkey
    {
        $credentialId = Base64UrlSafe::encodeUnpadded($credential->rawId);
        if ($credentialId === '') {
            throw $this->unrecognizedPasskeyException();
        }

        $query = Passkeys::passkeyModel()::where('credential_id', $credentialId);

        if ($lock) {
            $query->lockForUpdate();
        }

        /** @var Passkey|null $passkey */
        $passkey = $query->first();
        if (! $passkey instanceof Passkey) {
            throw $this->unrecognizedPasskeyException();
        }

        $this->assertPasskeyMatchesActiveGuard($passkey);

        return $passkey;
    }

    public function ensurePasskeyBelongsToUser(Passkey $passkey, ?PasskeyUser $user): void
    {
        $this->assertPasskeyMatchesActiveGuard($passkey);

        if (! $user instanceof PasskeyUser) {
            return;
        }

        $activeGuard = PasskeyGuardResolver::activeGuard();

        if ($passkey instanceof ScopedPasskey) {
            if (! $passkey->matchesAuthenticatable($user, $activeGuard)) {
                throw $this->unrecognizedPasskeyException();
            }

            return;
        }

        $storedId = PasskeyGuardResolver::normalizeIdentifier($passkey->getAttribute('user_id'));
        $userId = PasskeyGuardResolver::normalizeIdentifier($user->getAuthIdentifier());

        if ($storedId === null || $userId === null || ! hash_equals($storedId, $userId)) {
            throw $this->unrecognizedPasskeyException();
        }

        $storedType = $passkey->getAttribute('user_type');
        if ($storedType !== null && $storedType !== '') {
            if (! is_string($storedType)) {
                throw $this->unrecognizedPasskeyException();
            }

            $resolvedClass = PasskeyGuardResolver::resolveMorphClass($storedType);
            $expectedMorph = $user instanceof Model ? $user->getMorphClass() : $user::class;

            if (
                $resolvedClass === null
                || ($user::class !== $resolvedClass && ! (trim($storedType) === $expectedMorph && $user instanceof $resolvedClass))
            ) {
                throw $this->unrecognizedPasskeyException();
            }
        }

        $storedGuard = $passkey->getAttribute('guard_name');
        if ($activeGuard !== '' && $storedGuard !== null && $storedGuard !== '') {
            if (! is_string($storedGuard) || trim($storedGuard) !== $activeGuard) {
                throw $this->unrecognizedPasskeyException();
            }
        }

        $owner = $passkey->user;
        if (! $owner instanceof ($user::class)) {
            throw $this->unrecognizedPasskeyException();
        }
    }

    private function assertPasskeyMatchesActiveGuard(Passkey $passkey): void
    {
        if (PasskeyGuardResolver::normalizeIdentifier($passkey->getAttribute('user_id')) === null) {
            throw $this->unrecognizedPasskeyException();
        }

        $activeGuard = PasskeyGuardResolver::activeGuard();
        $expectedModel = ($activeGuard !== '' ? PasskeyGuardResolver::resolveModelForGuard($activeGuard) : null)
            ?? Passkeys::userModel();

        if (
            ! is_string($expectedModel)
            || ! class_exists($expectedModel)
            || ! is_subclass_of($expectedModel, PasskeyUser::class)
        ) {
            throw $this->unrecognizedPasskeyException();
        }

        $storedGuard = $passkey->getAttribute('guard_name');
        if ($storedGuard !== null && $storedGuard !== '') {
            if (! is_string($storedGuard) || $activeGuard === '' || trim($storedGuard) !== $activeGuard) {
                throw $this->unrecognizedPasskeyException();
            }
        }

        $storedType = $passkey->getAttribute('user_type');
        if ($storedType !== null && $storedType !== '') {
            if (! is_string($storedType)) {
                throw $this->unrecognizedPasskeyException();
            }

            $resolvedType = PasskeyGuardResolver::resolveMorphClass($storedType);
            $expectedMorph = is_subclass_of($expectedModel, Model::class)
                ? (new $expectedModel)->getMorphClass()
                : $expectedModel;

            if ($resolvedType === null || ($resolvedType !== $expectedModel && trim($storedType) !== $expectedMorph)) {
                throw $this->unrecognizedPasskeyException();
            }
        }

        $owner = $passkey->user;
        if (! $owner instanceof $expectedModel || ! $owner instanceof PasskeyUser) {
            throw $this->unrecognizedPasskeyException();
        }

        if ($passkey instanceof ScopedPasskey && ! $passkey->matchesAuthenticatable($owner, $activeGuard)) {
            throw $this->unrecognizedPasskeyException();
        }
    }

    private function unrecognizedPasskeyException(): InvalidPasskeyException
    {
        return InvalidPasskeyException::make(__('Passkey not recognized. It may have been removed from your account.'));
    }
}
