<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Passkeys;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passkeys\Contracts\PasskeyUser;
use PDO;
use Throwable;
use WeakMap;

final class PasskeyGuardResolver
{
    /**
     * Per-PDO column presence cache used outside unit tests so production Octane workers
     * avoid repeated information_schema round-trips while test migrations remain 100% live.
     *
     * @var WeakMap<PDO, array<string, array<string, bool>>>|null
     */
    private static ?WeakMap $schemaCache = null;

    public static function activeGuard(?ConfigRepository $config = null): string
    {
        $repo = self::resolveConfig($config);
        $guard = $repo?->get('passkeys.guard');

        if (is_string($guard) && trim($guard) !== '') {
            return trim($guard);
        }

        $fallback = $repo?->get('auth.defaults.guard', 'web');

        return is_string($fallback) && trim($fallback) !== '' ? trim($fallback) : 'web';
    }

    /**
     * @return class-string<Model>|null
     */
    public static function resolveModelForGuard(string $guard, ?ConfigRepository $config = null): ?string
    {
        $trimmedGuard = trim($guard);
        if ($trimmedGuard === '') {
            return null;
        }

        $repo = self::resolveConfig($config);
        if ($repo === null) {
            return null;
        }

        $provider = $repo->get("auth.guards.{$trimmedGuard}.provider");
        if (! is_string($provider) || trim($provider) === '') {
            return null;
        }

        $model = $repo->get('auth.providers.'.trim($provider).'.model');
        if (! is_string($model) || trim($model) === '' || ! class_exists($model)) {
            return null;
        }

        /** @var class-string<Model> $model */
        return $model;
    }

    public static function resolveGuardForUser(Authenticatable $user, ?ConfigRepository $config = null): string
    {
        $repo = self::resolveConfig($config);
        $active = self::activeGuard($repo);
        $activeModel = self::resolveModelForGuard($active, $repo);

        if ($activeModel !== null && ($user::class === $activeModel || $user instanceof $activeModel)) {
            return $active;
        }

        $guards = $repo?->get('auth.guards', []);
        if (is_array($guards)) {
            foreach (array_keys($guards) as $guardName) {
                if (! is_string($guardName) || trim($guardName) === '') {
                    continue;
                }

                $candidateModel = self::resolveModelForGuard($guardName, $repo);
                if ($candidateModel !== null && $candidateModel === $user::class) {
                    return trim($guardName);
                }
            }

            foreach (array_keys($guards) as $guardName) {
                if (! is_string($guardName) || trim($guardName) === '') {
                    continue;
                }

                $candidateModel = self::resolveModelForGuard($guardName, $repo);
                if ($candidateModel !== null && $user instanceof $candidateModel) {
                    return trim($guardName);
                }
            }
        }

        return $active;
    }

    public static function resolveTableForGuard(?string $guard = null, ?ConfigRepository $config = null): string
    {
        $repo = self::resolveConfig($config);
        $resolvedGuard = ($guard !== null && trim($guard) !== '')
            ? trim($guard)
            : self::activeGuard($repo);

        $mapped = $repo?->get("filament-kit.passkeys.guard_tables.{$resolvedGuard}");
        if (is_string($mapped) && trim($mapped) !== '') {
            return trim($mapped);
        }

        $defaultTable = $repo?->get('filament-kit.passkeys.table', 'passkeys');

        return is_string($defaultTable) && trim($defaultTable) !== '' ? trim($defaultTable) : 'passkeys';
    }

    /**
     * @return list<string>
     */
    public static function allConfiguredTables(?ConfigRepository $config = null): array
    {
        $repo = self::resolveConfig($config);
        $tables = [self::resolveTableForGuard(null, $repo)];

        $guardTables = $repo?->get('filament-kit.passkeys.guard_tables', []);
        if (is_array($guardTables)) {
            foreach ($guardTables as $tableName) {
                if (is_string($tableName) && trim($tableName) !== '') {
                    $tables[] = trim($tableName);
                }
            }
        }

        return array_values(array_unique($tables));
    }

    public static function tableHasColumn(string $table, string $column, ?string $connection = null): bool
    {
        $trimmedTable = trim($table);
        $trimmedColumn = trim($column);
        if ($trimmedTable === '' || $trimmedColumn === '') {
            return false;
        }

        $isUnitTests = function_exists('app') && app()->bound('env') && app()->runningUnitTests();

        try {
            $dbConnection = DB::connection($connection);

            if (! $isUnitTests) {
                $pdo = $dbConnection->getPdo();
                self::$schemaCache ??= new WeakMap;

                $pdoCache = self::$schemaCache[$pdo] ?? [];
                if (isset($pdoCache[$trimmedTable]) && array_key_exists($trimmedColumn, $pdoCache[$trimmedTable])) {
                    return $pdoCache[$trimmedTable][$trimmedColumn];
                }
            }

            $schema = Schema::connection($connection);
            $exists = $schema->hasTable($trimmedTable) && $schema->hasColumn($trimmedTable, $trimmedColumn);

            if (! $isUnitTests && isset($pdo)) {
                $pdoCache = self::$schemaCache[$pdo] ?? [];
                $pdoCache[$trimmedTable][$trimmedColumn] = $exists;
                self::$schemaCache[$pdo] = $pdoCache;
            }

            return $exists;
        } catch (Throwable) {
            return false;
        }
    }

    public static function flushSchemaCache(): void
    {
        self::$schemaCache = null;
    }

    /**
     * Resolve a stored polymorphic `user_type` string into a valid Eloquent PasskeyUser model class.
     *
     * Rejects empty values, non-existent classes, non-Eloquent classes, and models not implementing PasskeyUser.
     *
     * @return class-string<Model&PasskeyUser>|null
     */
    public static function resolveMorphClass(string $storedType): ?string
    {
        $trimmed = trim($storedType);
        if ($trimmed === '') {
            return null;
        }

        $resolved = Relation::getMorphedModel($trimmed) ?? $trimmed;
        if (! is_string($resolved) || ! class_exists($resolved)) {
            return null;
        }

        if (! is_subclass_of($resolved, Model::class) || ! is_subclass_of($resolved, PasskeyUser::class)) {
            return null;
        }

        /** @var class-string<Model&PasskeyUser> $resolved */
        return $resolved;
    }

    /**
     * Normalize an authenticatable primary key into a strict canonical string for constant-time comparison.
     *
     * Rejects null, booleans, floats, 0 / "0", negative integers, and blank strings, while keeping
     * string representations intact so weak-typing payloads like "1abc" or "01" never match 1.
     */
    public static function normalizeIdentifier(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value > 0 ? (string) $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        if ($value === '' || trim($value) === '') {
            return null;
        }

        if (preg_match('/^(?:0+|-\d+)$/', $value) === 1) {
            return null;
        }

        return $value;
    }

    private static function resolveConfig(?ConfigRepository $config = null): ?ConfigRepository
    {
        if ($config !== null) {
            return $config;
        }

        if (function_exists('app') && app()->bound('config')) {
            $resolved = app('config');

            return $resolved instanceof ConfigRepository ? $resolved : null;
        }

        return null;
    }
}
