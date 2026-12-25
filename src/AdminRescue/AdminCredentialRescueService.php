<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\AdminRescue;

use Closure;
use DateTimeImmutable;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Sunmingyang\FilamentKit\AdminRescue\Events\AdminPasskeysWereCleared;
use Sunmingyang\FilamentKit\AdminRescue\Events\AdminPasswordWasReset;
use Sunmingyang\FilamentKit\AdminRescue\Events\AdminTotpWasReset;

/**
 * 管理员凭证与二次验证救急核心服务。
 *
 * 统一承载：
 * - 重置登录密码（支持随机生成与手动指定，安全哈希写入，清空 remember_token 与可选数据库会话）
 * - 清空动态口令（TOTP 密钥与恢复码）
 * - 清空通行密钥（Passkey，严格经由目标账号自身关联删除，确保多态/跨账号零误删）
 *
 * 所有写操作均记录结构化审计日志并派发领域事件，绝不将明文密码或密钥写入任何日志。
 */
class AdminCredentialRescueService
{
    public const string MODE_GENERATED = 'generated';

    public const string MODE_MANUAL = 'manual';

    /**
     * 排除易混淆字符：I / O。
     */
    private const string UPPERCASE_CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    /**
     * 排除易混淆字符：l。
     */
    private const string LOWERCASE_CHARACTERS = 'abcdefghijkmnopqrstuvwxyz';

    /**
     * 排除易混淆字符：0 / 1。
     */
    private const string DIGIT_CHARACTERS = '23456789';

    public function __construct(
        private readonly AdminRescueAuthorization $authorization = new AdminRescueAuthorization,
    ) {}

    /**
     * 生成高强度随机密码（至少包含大写字母、小写字母与数字，排除易混淆字符）。
     */
    public function generatePassword(?int $length = null): string
    {
        $resolvedLength = $length ?? (int) config('filament-kit.admin_rescue.password_length', 16);

        if ($resolvedLength < 8) {
            throw new InvalidArgumentException('Generated password length must be at least 8 characters.');
        }

        $requiredClasses = [
            self::UPPERCASE_CHARACTERS,
            self::LOWERCASE_CHARACTERS,
            self::DIGIT_CHARACTERS,
        ];

        $characters = [];
        foreach ($requiredClasses as $class) {
            $characters[] = $this->randomCharacter($class);
        }

        $pool = implode('', $requiredClasses);
        while (count($characters) < $resolvedLength) {
            $characters[] = $this->randomCharacter($pool);
        }

        return $this->shuffleCharacters($characters);
    }

    /**
     * 重置目标管理员的登录密码。
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException
     */
    public function resetPassword(
        Model $target,
        ?string $plainPassword = null,
        ?Authenticatable $actor = null,
        ?Closure $afterReset = null,
        ?bool $clearSessions = null,
        ?string $ipAddress = null,
        bool $enforceAuthorization = false,
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
    ): PasswordResetResult {
        if ($enforceAuthorization) {
            $this->authorization->assertAuthorized(
                actor: $actor,
                target: $target,
                authorizeUsing: $authorizeUsing,
                allowSelf: $allowSelf,
                action: AdminRescueAuthorization::ACTION_RESET_PASSWORD,
            );
        }

        $mode = ($plainPassword === null || $plainPassword === '')
            ? self::MODE_GENERATED
            : self::MODE_MANUAL;

        if ($mode === self::MODE_MANUAL) {
            $minLength = max(1, (int) config('filament-kit.admin_rescue.min_password_length', 12));
            if (trim((string) $plainPassword) === '' || mb_strlen((string) $plainPassword) < $minLength) {
                throw new InvalidArgumentException("Password must be at least {$minLength} characters.");
            }
            $password = (string) $plainPassword;
        } else {
            $password = $this->generatePassword();
        }

        $passwordColumn = (string) config('filament-kit.admin_rescue.password_column', 'password');
        $rememberColumn = (string) config('filament-kit.admin_rescue.remember_token_column', 'remember_token');

        $attributes = [
            $passwordColumn => Hash::make($password),
        ];

        $rememberTokenCleared = false;
        if ($rememberColumn !== '' && $this->modelHasColumn($target, $rememberColumn)) {
            $attributes[$rememberColumn] = null;
            $rememberTokenCleared = true;
        }

        $target->forceFill($attributes)->save();

        $shouldClearSessions = $clearSessions ?? (bool) config('filament-kit.admin_rescue.clear_database_sessions', true);
        $sessionsCleared = $shouldClearSessions ? $this->clearDatabaseSessionsFor($target) : 0;

        $occurredAt = new DateTimeImmutable;
        $resolvedIp = $this->resolveIpAddress($ipAddress);

        $result = new PasswordResetResult(
            plainPassword: $password,
            targetKey: $this->resolveTargetKey($target),
            targetLabel: $this->resolveTargetLabel($target),
            targetEmail: $this->resolveTargetEmail($target),
            mode: $mode,
            rememberTokenCleared: $rememberTokenCleared,
            sessionsCleared: $sessionsCleared,
            resetAt: $occurredAt,
        );

        $this->writeAuditLog('filament_kit.admin_rescue.password_reset', [
            'action' => AdminRescueAuthorization::ACTION_RESET_PASSWORD,
            'mode' => $mode,
            'remember_token_cleared' => $rememberTokenCleared,
            'sessions_cleared' => $sessionsCleared,
            'ip_address' => $resolvedIp,
            ...$this->buildActorTargetContext($actor, $target),
        ]);

        Event::dispatch(new AdminPasswordWasReset(
            target: $target,
            actor: $actor,
            mode: $mode,
            rememberTokenCleared: $rememberTokenCleared,
            sessionsCleared: $sessionsCleared,
            ipAddress: $resolvedIp,
            occurredAt: $occurredAt,
        ));

        if ($afterReset !== null) {
            $afterReset($target, $result);
        }

        return $result;
    }

    /**
     * 判断目标管理员当前是否已绑定动态口令（TOTP）。
     */
    public function hasTotpEnabled(Model $target): bool
    {
        if ($target instanceof HasAppAuthentication) {
            $secret = $target->getAppAuthenticationSecret();
            if (is_string($secret) && $secret !== '') {
                return true;
            }
        }

        foreach ($this->configuredColumns('totp_secret_columns', ['app_authentication_secret', 'two_factor_secret', 'totp_secret']) as $column) {
            $raw = $target->getRawOriginal($column);
            if (is_string($raw) && $raw !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * 清空目标管理员已绑定的动态口令（TOTP）密钥、恢复码与确认时间戳。
     *
     * @throws AuthorizationException
     */
    public function resetTotp(
        Model $target,
        ?Authenticatable $actor = null,
        ?Closure $afterReset = null,
        ?string $ipAddress = null,
        bool $enforceAuthorization = false,
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
    ): TotpResetResult {
        if ($enforceAuthorization) {
            $this->authorization->assertAuthorized(
                actor: $actor,
                target: $target,
                authorizeUsing: $authorizeUsing,
                allowSelf: $allowSelf,
                action: AdminRescueAuthorization::ACTION_RESET_TOTP,
            );
        }

        $hadTotp = $this->hasTotpEnabled($target);
        $clearedFields = [];

        if ($target instanceof HasAppAuthentication) {
            $target->saveAppAuthenticationSecret(null);
            $clearedFields[] = 'app_authentication_secret';
        }

        if ($target instanceof HasAppAuthenticationRecovery) {
            $target->saveAppAuthenticationRecoveryCodes(null);
            $clearedFields[] = 'app_authentication_recovery_codes';
        }

        $candidateColumns = array_values(array_unique([
            ...$this->configuredColumns('totp_secret_columns', ['app_authentication_secret', 'two_factor_secret', 'totp_secret']),
            ...$this->configuredColumns('totp_recovery_columns', ['app_authentication_recovery_codes', 'two_factor_recovery_codes', 'totp_recovery_codes']),
            ...$this->configuredColumns('totp_confirmed_columns', ['two_factor_confirmed_at', 'totp_confirmed_at']),
        ]));

        $attributesToClear = [];
        foreach ($candidateColumns as $column) {
            if ($this->modelHasColumn($target, $column)) {
                $attributesToClear[$column] = null;
                $clearedFields[] = $column;
            }
        }

        if ($attributesToClear !== []) {
            $target->forceFill($attributesToClear)->save();
        }

        $clearedFields = array_values(array_unique($clearedFields));
        $occurredAt = new DateTimeImmutable;
        $resolvedIp = $this->resolveIpAddress($ipAddress);

        $result = new TotpResetResult(
            hadTotp: $hadTotp,
            clearedFields: $clearedFields,
            targetKey: $this->resolveTargetKey($target),
            targetLabel: $this->resolveTargetLabel($target),
            targetEmail: $this->resolveTargetEmail($target),
            resetAt: $occurredAt,
        );

        $this->writeAuditLog('filament_kit.admin_rescue.totp_reset', [
            'action' => AdminRescueAuthorization::ACTION_RESET_TOTP,
            'had_totp' => $hadTotp,
            'cleared_fields' => $clearedFields,
            'ip_address' => $resolvedIp,
            ...$this->buildActorTargetContext($actor, $target),
        ]);

        Event::dispatch(new AdminTotpWasReset(
            target: $target,
            actor: $actor,
            hadTotp: $hadTotp,
            clearedFields: $clearedFields,
            ipAddress: $resolvedIp,
            occurredAt: $occurredAt,
        ));

        if ($afterReset !== null) {
            $afterReset($target, $result);
        }

        return $result;
    }

    /**
     * 判断目标管理员模型是否声明了合法的 Passkey Eloquent 关联。
     */
    public function supportsPasskeys(Model $target): bool
    {
        return $this->resolvePasskeysRelation($target) !== null;
    }

    /**
     * 统计目标管理员当前已绑定的通行密钥（Passkey）数量。
     */
    public function countPasskeys(Model $target): int
    {
        $relation = $this->resolvePasskeysRelation($target);

        if ($relation === null) {
            return 0;
        }

        return (int) $relation->count();
    }

    /**
     * 清空目标管理员名下的全部通行密钥（Passkey）。
     *
     * 严格经由目标模型自身的 Eloquent 关联删除，物理隔离其他管理员及跨多态模型的 Passkey。
     *
     * @throws AuthorizationException
     */
    public function clearPasskeys(
        Model $target,
        ?Authenticatable $actor = null,
        ?Closure $afterClear = null,
        ?string $ipAddress = null,
        bool $enforceAuthorization = false,
        ?Closure $authorizeUsing = null,
        ?bool $allowSelf = null,
    ): PasskeysClearResult {
        if ($enforceAuthorization) {
            $this->authorization->assertAuthorized(
                actor: $actor,
                target: $target,
                authorizeUsing: $authorizeUsing,
                allowSelf: $allowSelf,
                action: AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS,
            );
        }

        $relation = $this->resolvePasskeysRelation($target);
        $supported = $relation !== null;
        $deletedCount = $supported ? (int) $relation->delete() : 0;

        $occurredAt = new DateTimeImmutable;
        $resolvedIp = $this->resolveIpAddress($ipAddress);

        $result = new PasskeysClearResult(
            deletedCount: $deletedCount,
            supported: $supported,
            targetKey: $this->resolveTargetKey($target),
            targetLabel: $this->resolveTargetLabel($target),
            targetEmail: $this->resolveTargetEmail($target),
            clearedAt: $occurredAt,
        );

        $this->writeAuditLog('filament_kit.admin_rescue.passkeys_cleared', [
            'action' => AdminRescueAuthorization::ACTION_CLEAR_PASSKEYS,
            'supported' => $supported,
            'deleted_count' => $deletedCount,
            'ip_address' => $resolvedIp,
            ...$this->buildActorTargetContext($actor, $target),
        ]);

        Event::dispatch(new AdminPasskeysWereCleared(
            target: $target,
            actor: $actor,
            deletedCount: $deletedCount,
            ipAddress: $resolvedIp,
            occurredAt: $occurredAt,
        ));

        if ($afterClear !== null) {
            $afterClear($target, $result);
        }

        return $result;
    }

    /**
     * @return Relation<Model, Model, mixed>|null
     */
    private function resolvePasskeysRelation(Model $target): ?Relation
    {
        $relationName = (string) config('filament-kit.admin_rescue.passkeys_relation', 'passkeys');

        if ($relationName === '' || ! method_exists($target, $relationName)) {
            return null;
        }

        $relation = $target->{$relationName}();

        return $relation instanceof Relation ? $relation : null;
    }

    /**
     * @param  list<string>  $defaults
     * @return list<string>
     */
    private function configuredColumns(string $key, array $defaults): array
    {
        $configured = config("filament-kit.admin_rescue.{$key}", $defaults);

        if (! is_array($configured)) {
            return $defaults;
        }

        $columns = [];
        foreach ($configured as $column) {
            if (is_string($column) && $column !== '') {
                $columns[] = $column;
            }
        }

        return $columns;
    }

    private function modelHasColumn(Model $target, string $column): bool
    {
        if (array_key_exists($column, $target->getAttributes())) {
            return true;
        }

        try {
            return Schema::connection($target->getConnectionName())->hasColumn($target->getTable(), $column);
        } catch (\Throwable) {
            return false;
        }
    }

    private function clearDatabaseSessionsFor(Model $target): int
    {
        if ((string) config('session.driver') !== 'database') {
            return 0;
        }

        $table = (string) config('session.table', 'sessions');
        $connection = config('session.connection');
        $connectionName = is_string($connection) && $connection !== '' ? $connection : null;

        try {
            $schema = Schema::connection($connectionName);
            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, 'user_id')) {
                return 0;
            }

            return (int) DB::connection($connectionName)
                ->table($table)
                ->where('user_id', $target->getKey())
                ->delete();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function writeAuditLog(string $message, array $context): void
    {
        $channel = config('filament-kit.admin_rescue.audit_log_channel');
        $logger = is_string($channel) && $channel !== '' ? Log::channel($channel) : Log::getFacadeRoot();

        $logger?->info($message, $context);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildActorTargetContext(?Authenticatable $actor, Model $target): array
    {
        return [
            'actor_id' => $actor?->getAuthIdentifier(),
            'actor_type' => $actor !== null ? $actor::class : null,
            'actor_identifier' => $actor instanceof Model ? $this->resolveTargetEmail($actor) ?? $this->resolveTargetLabel($actor) : null,
            'target_id' => $target->getKey(),
            'target_type' => $target::class,
            'target_identifier' => $this->resolveTargetEmail($target) ?? $this->resolveTargetLabel($target),
            'source' => app()->runningInConsole() ? 'console' : 'filament',
        ];
    }

    private function resolveTargetKey(Model $target): int|string
    {
        $key = $target->getKey();

        return is_int($key) || is_string($key) ? $key : (string) $key;
    }

    private function resolveTargetLabel(Model $target): string
    {
        foreach (['name', 'username', 'email'] as $attr) {
            $value = $target->getAttribute($attr);
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '#'.$this->resolveTargetKey($target);
    }

    private function resolveTargetEmail(Model $target): ?string
    {
        $email = $target->getAttribute('email');

        return is_string($email) && trim($email) !== '' ? trim($email) : null;
    }

    private function resolveIpAddress(?string $explicit): ?string
    {
        if ($explicit !== null && $explicit !== '') {
            return $explicit;
        }

        if (app()->runningInConsole()) {
            return null;
        }

        try {
            return request()?->ip();
        } catch (\Throwable) {
            return null;
        }
    }

    private function randomCharacter(string $characters): string
    {
        return $characters[random_int(0, strlen($characters) - 1)];
    }

    /**
     * @param  list<string>  $characters
     */
    private function shuffleCharacters(array $characters): string
    {
        for ($index = count($characters) - 1; $index > 0; $index--) {
            $swapIndex = random_int(0, $index);

            [$characters[$index], $characters[$swapIndex]] = [$characters[$swapIndex], $characters[$index]];
        }

        return implode('', $characters);
    }
}
