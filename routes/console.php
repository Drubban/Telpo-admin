<?php

use Illuminate\Support\Facades\Schedule;

// Limpieza diaria: solo borra muestras de senal viejas; eventos y topes se conservan (TELPO_RETENTION_DAYS=0).
Schedule::command('telpo:prune')->dailyAt('03:30');

// Reintenta alertas de consumo que no se pudieron enviar (requiere el programador: php artisan schedule:work).
Schedule::command('telpo:send-alerts')->everyTenMinutes();

// Suelta las actualizaciones programadas a su hora y reintenta a las unidades sin conexion.
// Requiere el programador corriendo cada minuto (php artisan schedule:run desde el Programador de tareas).
Schedule::command('telpo:dispatch-schedules')->everyMinute()->withoutOverlapping(5);
