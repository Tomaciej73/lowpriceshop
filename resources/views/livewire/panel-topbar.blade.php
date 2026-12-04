<x-filament-panels::topbar :navigation="$navigation" :data-app-name="config('app.name')"
    :x-init="'$el.querySelector(\'nav\')?.setAttribute(\'aria-label\', '.\Illuminate\Support\Js::from(__('Top navigation')).')'" />
