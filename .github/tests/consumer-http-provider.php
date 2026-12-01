<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        config(['auth.guards.thumbnail-smoke' => ['driver' => 'thumbnail-smoke', 'provider' => 'users']]);
        Auth::viaRequest('thumbnail-smoke', static function (Request $request): ?User {
            $user = User::query()->where('email', $request->getUser())->first();

            return $user !== null && Hash::check((string) $request->getPassword(), $user->password) ? $user : null;
        });
        Auth::shouldUse('thumbnail-smoke');

        Gate::define('thumbnails.view', static fn (User $user, string|Media $source): bool => $source instanceof Media
            && $source->model_type === User::class && $source->model_id === $user->getKey()
            && $source->getCustomProperty('allow_thumbnail') === true);
    }
}
