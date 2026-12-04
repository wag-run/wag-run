<x-layouts::error :code="$exception->getStatusCode()" :title="__('errors.server_error.title')" :message="__('errors.server_error.message', ['app' => config('app.name')])" retry />
