{{--
    TEMPORARY (local only): a plain root view for the React gallery at
    /dev/ui, without the sidebar, to compare with /dev/flux. Remove with it.
--}}
<!DOCTYPE html>
<html lang="en" class="dark">
    <head>
        <meta charset="utf-8" />
        <meta name="viewport" content="width=device-width, initial-scale=1.0" />
        <title>React gallery</title>
        @fonts
        @vite(['resources/css/app.css', 'resources/js/inertia/app.tsx'])
        @fluxAppearance
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        @inertia
    </body>
</html>
