@inject('thumbnails', 'ApiMedia\Thumbnails\Thumbnails')
<article
    data-fluent="{{ thumb($article->cover?->path)->width(200) }}"
    data-short="{{ thumb_url($article->cover?->path, 'w=200') }}"
    data-service="{{ $thumbnails->for($article->cover?->path)->url(refresh: true) }}"
></article>
