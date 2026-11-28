<?php

namespace App\Models;

use BalajiDharma\LaravelMenu\Traits\LaravelCategories;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Spatie\Permission\Contracts\Role as RoleContract;
use Spatie\Permission\Traits\HasRoles;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasFactory, LaravelCategories, Notifiable, LogsActivity;
    use HasRoles {
        assignRole as protected baseAssignRole;
        syncRoles as protected baseSyncRoles;
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'username',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    public static function boot()
    {
        parent::boot();

        static::saving(function ($model) {
            $model->setUsername();
        });
    }

    /**
     * Assign roles, preventing escalation to the super admin role by actors
     * who are not super admins themselves.
     */
    public function assignRole(...$roles)
    {
        return $this->baseAssignRole(...$this->guardSuperAdminRoles($roles));
    }

    /**
     * Sync roles, preventing escalation to the super admin role by actors
     * who are not super admins themselves.
     */
    public function syncRoles(...$roles)
    {
        return $this->baseSyncRoles(...$this->guardSuperAdminRoles($roles));
    }

    /**
     * Strip the super admin role from a role list when the acting user is not
     * a super admin. Non web contexts (console, seeders, queued jobs) have no
     * authenticated actor and are left untouched.
     *
     * @param  array<int, mixed>  $roles
     * @return array<int, mixed>
     */
    protected function guardSuperAdminRoles(array $roles): array
    {
        $superAdmin = config('admin.roles.super_admin', 'super-admin');
        $actor = Auth::user();

        if (! $actor || $actor->hasRole($superAdmin)) {
            return $roles;
        }

        $filtered = collect($roles)
            ->flatten()
            ->reject(fn ($role) => $this->isSuperAdminRole($role, $superAdmin))
            ->values()
            ->all();

        return [$filtered];
    }

    /**
     * Determine whether a role reference (name, id or model) resolves to the
     * configured super admin role.
     */
    protected function isSuperAdminRole($role, string $superAdmin): bool
    {
        if ($role instanceof RoleContract) {
            return $role->name === $superAdmin;
        }

        if (is_int($role) || (is_string($role) && ctype_digit($role))) {
            $model = Role::find((int) $role);

            return $model !== null && $model->name === $superAdmin;
        }

        return is_string($role) && $role === $superAdmin;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'username', 'email'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn (string $eventName) => "User has been {$eventName}");
    }

    protected function usernameExists(string $username): bool
    {
        return self::where('username', $username)->exists();
    }

    public function setUsername(): void
    {
        // Early return if username is already set
        if ($this->username) {
            return;
        }

        $baseUsername = $this->generateBaseUsername();
        $this->username = $this->generateUniqueUsername($baseUsername);
    }

    private function generateBaseUsername(): string
    {
        return Str::of($this->name)
            ->ascii()
            ->lower()
            ->replaceMatches('/[\s._-]+/', '') // Replace multiple special characters at once
            ->trim();
    }

    private function generateUniqueUsername(string $baseUsername): string
    {
        $username = $baseUsername;

        // If base username is already unique, return it
        if (! $this->usernameExists($username)) {
            return $username;
        }

        // Generate a random suffix between 100000 and 999999
        $suffix = random_int(100000, 999999);
        $username = $baseUsername.$suffix;

        // In the unlikely case of collision, increment until unique
        while ($this->usernameExists($username)) {
            $suffix++;
            $username = $baseUsername.$suffix;
        }

        return $username;
    }
}
