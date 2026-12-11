<?php

namespace App\Providers;

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\ServiceProvider;
use DB;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::statement("SET time_zone = '+05:00'");
        require_once app_path('Helpers/helpers.php');

        // PHP mail() as a mail driver (the second step of the "resilient" mailer in config/mail.php).
        Mail::extend('phpmail', fn () => new \App\Mail\Transport\PhpMailTransport());

        // Everyone who added a second email also gets a (hidden) copy of every email sent to their main address.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($event) {
            if ($event->message instanceof \Symfony\Component\Mime\Email) {
                \App\Services\SecondaryEmail::addCopies($event->message);
            }
        });

    }
}
