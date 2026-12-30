<?php

declare(strict_types=1);

namespace Sunmingyang\FilamentKit\Passkeys\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Polymorphic & guard-aware HasMany relation that remains 100% return-type covariant
 * with `Laravel\Passkeys\Contracts\PasskeyUser::passkeys(): HasMany`.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasMany<TRelatedModel, TDeclaringModel>
 */
class IsolatedPasskeyHasMany extends HasMany
{
    /**
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $parent
     */
    public function __construct(
        Builder $query,
        Model $parent,
        string $foreignKey,
        string $localKey,
        private readonly ?string $morphTypeColumn = null,
        private readonly ?string $morphClass = null,
        private readonly ?string $guardColumn = null,
        private readonly ?string $defaultGuardName = null,
    ) {
        parent::__construct($query, $parent, $foreignKey, $localKey);
    }

    public function addConstraints(): void
    {
        if (static::$constraints) {
            if ($this->morphTypeColumn !== null && $this->morphClass !== null) {
                $this->getRelationQuery()->where(
                    $this->related->qualifyColumn($this->morphTypeColumn),
                    '=',
                    $this->morphClass,
                );
            }

            parent::addConstraints();
        }
    }

    public function addEagerConstraints(array $models): void
    {
        parent::addEagerConstraints($models);

        if ($this->morphTypeColumn !== null && $this->morphClass !== null) {
            $this->getRelationQuery()->where(
                $this->related->qualifyColumn($this->morphTypeColumn),
                '=',
                $this->morphClass,
            );
        }
    }

    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*']): Builder
    {
        $existenceQuery = parent::getRelationExistenceQuery($query, $parentQuery, $columns);

        if ($this->morphTypeColumn !== null && $this->morphClass !== null) {
            $existenceQuery->where(
                $query->qualifyColumn($this->morphTypeColumn),
                '=',
                $this->morphClass,
            );
        }

        return $existenceQuery;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return TRelatedModel
     */
    public function create(array $attributes = [])
    {
        return tap($this->related->newInstance($attributes), function (Model $instance) use ($attributes): void {
            if ($this->morphTypeColumn !== null && array_key_exists($this->morphTypeColumn, $attributes)) {
                $instance->setAttribute($this->morphTypeColumn, $attributes[$this->morphTypeColumn]);
            }

            if ($this->guardColumn !== null && array_key_exists($this->guardColumn, $attributes)) {
                $instance->setAttribute($this->guardColumn, $attributes[$this->guardColumn]);
            }

            $this->setForeignAttributesForCreate($instance);
            $this->applyInverseRelationToModel($instance);
            $instance->save();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return TRelatedModel
     */
    public function forceCreate(array $attributes = [])
    {
        $attributes = array_merge($this->getQuery()->pendingAttributes, $attributes);
        $attributes[$this->getForeignKeyName()] = $this->getParentKey();

        if (
            $this->morphTypeColumn !== null
            && $this->morphClass !== null
            && (! array_key_exists($this->morphTypeColumn, $attributes) || $attributes[$this->morphTypeColumn] === null || $attributes[$this->morphTypeColumn] === '')
        ) {
            $attributes[$this->morphTypeColumn] = $this->morphClass;
        }

        if (
            $this->guardColumn !== null
            && $this->defaultGuardName !== null
            && $this->defaultGuardName !== ''
            && (! array_key_exists($this->guardColumn, $attributes) || $attributes[$this->guardColumn] === null || $attributes[$this->guardColumn] === '')
        ) {
            $attributes[$this->guardColumn] = $this->defaultGuardName;
        }

        return $this->applyInverseRelationToModel($this->related->forceCreate($attributes));
    }

    protected function setForeignAttributesForCreate(Model $model): void
    {
        parent::setForeignAttributesForCreate($model);

        if ($this->morphTypeColumn !== null && $this->morphClass !== null) {
            $existingType = $model->getAttribute($this->morphTypeColumn);
            if ($existingType === null || $existingType === '') {
                $model->setAttribute($this->morphTypeColumn, $this->morphClass);
            }
        }

        if ($this->guardColumn !== null && $this->defaultGuardName !== null && $this->defaultGuardName !== '') {
            $existingGuard = $model->getAttribute($this->guardColumn);
            if ($existingGuard === null || $existingGuard === '') {
                $model->setAttribute($this->guardColumn, $this->defaultGuardName);
            }
        }
    }
}
