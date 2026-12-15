<?php

namespace App\Models;

use App\Enums\Role;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'is_demo'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            // Reading $user->role gives a Role enum, not a raw string.
            'role' => Role::class,
            'is_demo' => 'boolean',
        ];
    }

    /** True if the user has any of the given roles. */
    public function hasRole(Role ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    /** The warehouses a staff member works at. Admins and managers have none: they work everywhere. */
    public function warehouses(): BelongsToMany
    {
        return $this->belongsToMany(Warehouse::class);
    }

    /**
     * Does this user work at the warehouse? Without one: at any warehouse?
     *
     * If the warehouses are already loaded (UserResource loads them once to
     * ask about every warehouse), this checks that list instead of querying.
     * A loaded list can be out of date after attach()/detach() on the same
     * object: call unsetRelation('warehouses') or load('warehouses') then.
     */
    public function worksAt(?int $warehouseId = null): bool
    {
        if ($this->relationLoaded('warehouses')) {
            return $warehouseId === null
                ? $this->warehouses->isNotEmpty()
                : $this->warehouses->contains($warehouseId);
        }

        return $warehouseId === null
            ? $this->warehouses()->exists()
            : $this->warehouses()->whereKey($warehouseId)->exists();
    }
}
