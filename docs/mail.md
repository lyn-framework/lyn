# Mail & Notifications

`Lyn\Mail\Mailer` sends transactional email with zero Composer dependencies — supporting pure-PHP **SMTP** (TLS/STARTTLS + AUTH PLAIN/LOGIN), **Resend**, **Postmark**, **Mailgun**, local log delivery, **`.lyn` component email templates**, durable background **`Queue`** dispatch, and **`Mailer::fake()`** for testing.

## Configure a Transport

```php
// bootstrap.php
use Lyn\Mail\Mailer;

// Option A: SMTP (STARTTLS on 587, SSL on 465, or 'none' for Mailpit/localhost:1025)
Mailer::useSmtp(
    host: env('SMTP_HOST', '127.0.0.1'),
    port: (int) env('SMTP_PORT', '587'),
    username: env('SMTP_USER'),
    password: env('SMTP_PASS'),
    encryption: 'tls',
    defaultFromEmail: 'noreply@myapp.com',
    defaultFromName: 'My App',
);

// Option B: HTTP APIs (Resend, Postmark, Mailgun)
Mailer::useResend(env('RESEND_API_KEY'), 'noreply@myapp.com', 'My App');
// Mailer::usePostmark(env('POSTMARK_TOKEN'), 'noreply@myapp.com');
// Mailer::useMailgun(env('MAILGUN_KEY'), 'mg.myapp.com', 'noreply@myapp.com');
```

## Sending & Queueing Emails (with `.lyn` Components)

```php
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;

$msg = Message::make()
    ->to('elena@shiftgrid.io', 'Elena Vance')
    ->subject('Your Weekly Shift Roster')
    ->component('App\\Ui\\Emails\\RosterPublished', ['week' => 'Dec 14 – Dec 20'])
    ->attachData($csvBytes, 'roster.csv', 'text/csv');

// Synchronous send:
Mailer::send($msg);

// Non-blocking durable Queue delivery (processed by `lyn queue:work --queue=mail`):
$jobId = Mailer::queue($msg, queue: 'mail');
```

## Testing Emails

```php
Mailer::fake();
// ... trigger action ...
Mailer::assertSent(fn (Message $m): bool => $m->subject === 'Your Weekly Shift Roster');
```
