<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class TestMail extends Command
{
    protected $signature = 'telpo:test-mail {to? : Correo destino (por defecto, TELPO_ALERT_EMAILS)}';

    protected $description = 'Envia un correo de prueba para comprobar la configuracion MAIL_* del .env';

    public function handle(): int
    {
        $to = $this->argument('to') ?: (config('telpo.alert_emails')[0] ?? null);
        if (! $to) {
            $this->error('Indica un destino: php artisan telpo:test-mail correo@ejemplo.com (o llena TELPO_ALERT_EMAILS).');

            return self::FAILURE;
        }

        $this->line('Mailer: '.config('mail.default').' · Servidor: '.config('mail.mailers.'.config('mail.default').'.host', '—')
            .':'.config('mail.mailers.'.config('mail.default').'.port', '—').' · De: '.config('mail.from.address'));

        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            $this->warn('MAIL_MAILER es "'.config('mail.default').'": no sale ningun correo real. Cambialo a smtp en el .env y ejecuta php artisan config:clear.');
        }

        try {
            Mail::raw('Correo de prueba de Telpo Admin. Si lo lees, las alertas de consumo podran llegar a este buzon.', function ($m) use ($to) {
                $m->to($to)->subject('Prueba de correo · Telpo Admin');
            });
        } catch (\Throwable $e) {
            $this->error('No se pudo enviar: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Enviado a {$to}. Revisa tambien la carpeta de spam.");

        return self::SUCCESS;
    }
}
