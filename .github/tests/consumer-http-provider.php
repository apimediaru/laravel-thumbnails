<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::define('thumbnails.view', static fn (?User $user, string|Media $source): bool => $source instanceof Media
            && $source->getCustomProperty('allow_thumbnail') === true);
    }
}
