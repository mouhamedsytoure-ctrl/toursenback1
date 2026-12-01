<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'role', 'telephone', 'is_active',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password'          => 'hashed',
        'is_active'         => 'boolean',
    ];

    // --- Roles ---
    public function isSuperAdmin(): bool { return $this->role === 'super_admin'; }
    public function isAdmin(): bool      { return $this->role === 'admin'; }
    public function isLocataire(): bool  { return $this->role === 'locataire'; }
    // personnel de l'agence (super admin + secretaires) : tout sauf un locataire
    public function isPersonnel(): bool  { return $this->isSuperAdmin() || $this->isAdmin(); }

    // mot de passe provisoire unique par locataire (remplace l'ancien "passer" commun a tous,
    // devinable puisque l'identifiant prenom.nom l'est aussi). Alphabet sans caracteres
    // ambigus (0/o, 1/l/i) pour etre recopie sans erreur depuis un mail ou un ecran.
    // 10 caracteres sur 31 symboles ~ 50 bits, largement hors de portee avec le throttle du login.
    public static function genererMotDePasse(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $max = strlen($alphabet) - 1;
        $mdp = '';
        for ($i = 0; $i < 10; $i++) {
            $mdp .= $alphabet[random_int(0, $max)];
        }
        return substr($mdp, 0, 5) . '-' . substr($mdp, 5);
    }

    // --- Relations ---
    public function adminPermissions(): HasMany
    {
        return $this->hasMany(AdminPermission::class);
    }

    public function contrats(): HasMany
    {
        return $this->hasMany(Contrat::class);
    }

    public function reclamations(): HasMany
    {
        return $this->hasMany(Reclamation::class);
    }

    // $action : view | create | update | delete. Le super admin passe toujours.
    public function hasPermission(string $module, string $action): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }
        $perm = $this->adminPermissions()->where('module', $module)->first();
        return $perm ? (bool) $perm->{'can_' . $action} : false;
    }

    // "prenom.nom@sits.sn" — identifiant de connexion, pas une vraie boite mail.
    // Le vrai contact du locataire c'est Contrat::preneur_email.
    public static function genererEmailConnexion(string $nom, ?int $excludeUserId = null): string
    {
        $slug = (string) Str::of($nom)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '.')->trim('.');
        $base = $slug !== '' ? $slug : 'locataire';
        $domaine = config('app.login_email_domain');

        $existe = fn (string $email) => static::where('email', $email)
            ->when($excludeUserId, fn ($q) => $q->where('id', '!=', $excludeUserId))
            ->exists();

        $email = "{$base}@{$domaine}";
        $i = 2;
        while ($existe($email)) {
            $email = "{$base}{$i}@{$domaine}";
            $i++;
        }

        return $email;
    }
}
