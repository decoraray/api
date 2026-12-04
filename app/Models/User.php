<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Events\OneTimePassGenerated;
use Spatie\Permission\Traits\HasRoles;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasRoles;

    protected static function booted(): void
    {
        // Leads that were recorded by phone before the person had an account follow them here.
        static::saved(function (User $user) {
            if ($user->phone && ($user->wasRecentlyCreated || $user->wasChanged('phone'))) {
                app(\App\Services\Leads\LeadService::class)->linkCustomer($user);
            }
        });
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'uuid',
        'name',
        'surname',
        'email',
        'phone',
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
        'one_time_password',
        'one_time_password_created_at',
        'security',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    public function isAdmin()
    {
        return $this->role == 'admin';
    }

    public function isUser()
    {
        return $this->role == 'user';
    }

    /**
     * Every back-office role. The admin gets a permission list, sign-ins are audited and the staff screen
     * lists people only for these: a role missing here is locked out of the admin.
     */
    public const STAFF_ROLES = ['SuperAdmin', 'Sales', 'Technic', 'Catalog', 'Designer', 'Warehouse', 'Purchasing', 'Accounting', 'Admin'];

    public function isStaff(): bool
    {
        return $this->hasAnyRole(self::STAFF_ROLES);
    }

    public function createToken($name)
    {
        return $this->createToken($name)->plainTextToken;
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function cart()
    {
        return $this->hasOne(Cart::class);
    }

    public function addresses()
    {
        return $this->hasMany(Address::class);
    }

    public function getCartAttribute()
    {
        return $this->cart()->first();
    }

    public function comments()
    {
        return $this->hasMany(Comment::class);
    }

    // get full name 
    public function getFullNameAttribute()
    {
        return $this->name . ' ' . $this->surname;
    }

    public function generateOneTimePassword()
    {
        // config('auth.otp.expire');
        $this->one_time_password = rand(100000, 999999);
        $this->one_time_password_created_at = now();
        $this->save();

        event(new OneTimePassGenerated($this));

        return true;
    }

    protected function clearOneTimePassword()
    {
        $this->one_time_password = null;
        $this->one_time_password_created_at = null;
        $this->save();
    }

    public function verifyOneTimePassword($password): bool
    {

        if ($this->one_time_password == null || $this->one_time_password_created_at == null) {
            return false;
        }

        // check if time is expired 
        $expired = now()->subMinutes(config('auth.otp.expire')) > $this->one_time_password_created_at;
        if ($expired) {
            $this->clearOneTimePassword();
            return false;
        }

        // check if password is correct
        if ($password ==  $this->one_time_password) {

            $this->phone_verified_at = now();
            $this->clearOneTimePassword(); // this method save the model

            return true;
        }

        return false;
    }
}
