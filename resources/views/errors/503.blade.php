<x-layouts::error code="503" :title="__('errors.maintenance.title')" :message="__('errors.maintenance.message', ['app' => config('app.name')])" retry :dashboard="false" />
