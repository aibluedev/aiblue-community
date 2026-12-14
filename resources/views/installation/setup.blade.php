<!doctype html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <meta name="referrer" content="no-referrer">
    <title>{{ $t('Install Community') }} · aiBlue</title>
    @vite('resources/css/app.css')
    <script>if (matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark');</script>
</head>
<body class="min-h-screen bg-background p-4 font-sans text-foreground antialiased sm:p-8">
<main class="mx-auto max-w-3xl space-y-6" id="main">
    <header class="space-y-3">
        <p class="text-sm text-muted-foreground">aiBlue Community</p>
        <h1 class="text-2xl font-semibold">{{ $t('Install Community') }}</h1>
        <p class="text-muted-foreground">{{ $t('Create your independent local installation. No Core, central account or paid model call is required.') }}</p>
    </header>
    @if($error)
        <p role="alert" class="rounded-lg border border-destructive p-4 text-destructive">{{ $t($error) }}</p>
    @endif
    @if($completed)
        <section class="surface space-y-4 p-6">
            <h2 class="text-xl font-medium">{{ $t('Installation completed and sealed') }}</h2>
            <p>{{ $t('Your local Admin was created. Email verification and MFA have not been completed automatically.') }}</p>
            <p>{{ $t('Email delivery has not been tested. Sign in and explicitly request the verification email. SMTP acceptance is not proof of inbox delivery.') }}</p>
            <ol class="list-decimal space-y-2 ps-6">
                <li>{{ $t('Start the documented workers and check application readiness.') }}</li>
                <li>{{ $t('Sign in, verify your email and enroll MFA in Security settings.') }}</li>
                <li>{{ $t('Open Administration, choose your authorized workspace and configure API integrations.') }}</li>
            </ol>
            <a class="inline-flex rounded-md bg-primary px-4 py-2 text-primary-foreground focus-visible:outline-2" href="/login">{{ $t('Sign in') }}</a>
        </section>
    @else
        <form method="post" action="/install/locale" class="flex flex-wrap items-end gap-3">
            @csrf
            <label class="grid gap-2" for="locale">{{ $t('Language') }}
                <select class="rounded-md border bg-background p-2" id="locale" name="locale">
                    @foreach($locales as $code => $pack)<option value="{{ $code }}" @selected($locale === $code)>{{ $pack['native_name'] }}</option>@endforeach
                </select>
            </label>
            <button class="rounded-md border px-4 py-2 focus-visible:outline-2" type="submit">{{ $t('Apply language') }}</button>
        </form>
        @if($checks === null)
            <section class="surface space-y-4 p-6">
                <h2 class="text-lg font-medium">{{ $t('Prove installation ownership') }}</h2>
                <p class="text-sm text-muted-foreground">{{ $t('Read ownership.key privately on this server. Enter the one-time proof here, never in a URL, log or chat.') }}</p>
                <form method="post" action="/install/claim" class="space-y-4" autocomplete="off">
                    @csrf
                    <label for="ownership_proof" class="grid gap-2">{{ $t('Private ownership proof') }}
                        <input class="rounded-md border bg-background p-3" id="ownership_proof" name="ownership_proof" type="password" required minlength="64" maxlength="64" autocomplete="off">
                    </label>
                    <button class="rounded-md bg-primary px-4 py-2 text-primary-foreground focus-visible:outline-2" type="submit">{{ $t('Verify ownership') }}</button>
                </form>
            </section>
        @else
            <section class="surface space-y-4 p-6">
                <h2 class="text-lg font-medium">{{ $t('Environment checks') }}</h2>
                <p class="text-sm text-muted-foreground">{{ $t('The supplied PostgreSQL and Redis stack is verified without exposing its credentials. Failed checks must be corrected on the server before continuing.') }}</p>
                <ul class="grid gap-2 sm:grid-cols-2">
                @foreach($checks as $name => $passed)
                    <li class="flex justify-between gap-2 rounded-md border p-2"><span>{{ $t($checkLabels[$name] ?? str_replace('extension_', 'PHP · ', $name)) }}</span><strong class="{{ $passed ? 'text-success' : 'text-destructive' }}">{{ $t($passed ? 'Ready' : 'Needs attention') }}</strong></li>
                @endforeach
                </ul>
                <a href="/install" class="underline">{{ $t('Recheck environment') }}</a>
            </section>
            <form action="/install/initialize" method="post" class="surface space-y-6 p-6">
                @csrf
                <fieldset class="grid gap-4 sm:grid-cols-2"><legend class="mb-4 text-lg font-medium">{{ $t('Installation settings') }}</legend>
                    <label for="public_url" class="grid gap-2">{{ $t('Public URL') }}<input class="rounded-md border bg-background p-3" id="public_url" name="public_url" type="url" value="{{ config('app.url') }}" maxlength="250" required></label>
                    <label for="timezone" class="grid gap-2">{{ $t('Timezone') }}<select class="rounded-md border bg-background p-3" id="timezone" name="timezone">@foreach(DateTimeZone::listIdentifiers() as $zone)<option @selected($zone === config('app.timezone'))>{{ $zone }}</option>@endforeach</select></label>
                    <label for="installation_name" class="grid gap-2">{{ $t('Installation name') }}<input class="rounded-md border bg-background p-3" id="installation_name" name="installation_name" maxlength="120" required></label>
                </fieldset>
                <fieldset class="grid gap-4 sm:grid-cols-2"><legend class="mb-4 text-lg font-medium">{{ $t('First local Admin') }}</legend>
                    <label for="name" class="grid gap-2">{{ $t('Name') }}<input class="rounded-md border bg-background p-3" id="name" name="name" maxlength="120" autocomplete="name" required></label>
                    <label for="email" class="grid gap-2">{{ $t('Email') }}<input class="rounded-md border bg-background p-3" id="email" name="email" type="email" maxlength="254" autocomplete="username" required></label>
                    <label for="password" class="grid gap-2">{{ $t('Password (at least 12 characters)') }}<input class="rounded-md border bg-background p-3" id="password" name="password" type="password" minlength="12" maxlength="1024" autocomplete="new-password" required></label>
                    <label for="password_confirmation" class="grid gap-2">{{ $t('Confirm password') }}<input class="rounded-md border bg-background p-3" id="password_confirmation" name="password_confirmation" type="password" minlength="12" maxlength="1024" autocomplete="new-password" required></label>
                </fieldset>
                <fieldset class="grid gap-4 sm:grid-cols-2"><legend class="mb-4 text-lg font-medium">{{ $t('Email configuration') }}</legend>
                    <label for="mail_mode" class="grid gap-2">{{ $t('Email configuration') }}<select class="rounded-md border bg-background p-3" id="mail_mode" name="mail_mode"><option value="server">{{ $t('Use supplied server configuration') }}</option><option value="smtp">{{ $t('Configure SMTP below') }}</option></select></label>
                    <label for="mail_host" class="grid gap-2">{{ $t('SMTP host') }}<input class="rounded-md border bg-background p-3" id="mail_host" name="mail_host" maxlength="253" autocomplete="off"></label>
                    <label for="mail_port" class="grid gap-2">{{ $t('SMTP port') }}<input class="rounded-md border bg-background p-3" id="mail_port" name="mail_port" type="number" min="1" max="65535"></label>
                    <label for="mail_scheme" class="grid gap-2">{{ $t('SMTP transport') }}<select class="rounded-md border bg-background p-3" id="mail_scheme" name="mail_scheme"><option value="smtp">SMTP / STARTTLS</option><option value="smtps">SMTPS</option></select></label>
                    <label for="mail_username" class="grid gap-2">{{ $t('SMTP username') }}<input class="rounded-md border bg-background p-3" id="mail_username" name="mail_username" maxlength="1024" autocomplete="off"></label>
                    <label for="mail_password" class="grid gap-2">{{ $t('SMTP password') }}<input class="rounded-md border bg-background p-3" id="mail_password" name="mail_password" type="password" maxlength="4096" autocomplete="off"></label>
                    <label for="mail_from" class="grid gap-2">{{ $t('Sender email') }}<input class="rounded-md border bg-background p-3" id="mail_from" name="mail_from" type="email" maxlength="254"></label>
                </fieldset>
                <p class="text-sm text-muted-foreground">{{ $t('SMTP secrets remain server-side. Saving configuration does not prove delivery. No provider API credentials are required here.') }}</p>
                <p class="text-sm text-muted-foreground">{{ $t('If setup is interrupted, resume with the same ownership proof. Saved installation settings are not overwritten. Never reset existing data or regenerate APP_KEY.') }}</p>
                <button class="rounded-md bg-primary px-4 py-2 text-primary-foreground focus-visible:outline-2 disabled:opacity-50" type="submit" @disabled(in_array(false, $checks, true))>{{ $t('Initialize and seal installation') }}</button>
            </form>
        @endif
    @endif
</main>
</body>
</html>
