<x-mail::message>
# @lang('Hello!')

@foreach ($introLines as $line)
{{ $line }}

@endforeach

<x-mail::button :url="$approveUrl">
{{ __('inbox.show.approve') }}
</x-mail::button>

<x-mail::button :url="$rejectUrl" color="error">
{{ __('inbox.show.reject') }}
</x-mail::button>

{{ __('notifications.assignment.buttons_work_without_signing_in', ['days' => \App\Notifications\AssignmentNotification::LINK_DAYS]) }}

{{ __('notifications.assignment.or_review_the_full_request', ['url' => $reviewUrl, 'app' => config('app.name')]) }}

@lang('Regards,')<br>
{{ config('app.name') }}
</x-mail::message>
