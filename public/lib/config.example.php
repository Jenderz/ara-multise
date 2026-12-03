<?php

/**
 * ARA E-COMMERCE MULTISEDE — PLANTILLA DE CONFIGURACIÓN DE TIENDA (TENANT)
 *
 * INSTRUCCIONES:
 * 1. En arquitectura de Núcleo Compartido (CloudPanel Opción A):
 *    Guarda este archivo como: /home/ara-core/tenants/<dominio>/config.php
 * 2. En desarrollo local o instalación independiente:
 *    Copia este archivo como: public/lib/config.php
 * 3. NUNCA subas archivos config.php reales a Git (están bloqueados en .gitignore).
 */

return [
    'host'           => '127.0.0.1',
    'db'             => 'nombre_de_tu_base_datos', // CAMBIAR por la BD de la tienda
    'user'           => 'root',                    // CAMBIAR por el usuario MySQL
    'pass'           => '',                        // CAMBIAR por la contraseña MySQL
    'charset'        => 'utf8mb4',
    'timezone'       => 'America/Caracas',
    'mysql_timezone' => '-04:00',

    // --- CONFIGURACIÓN WEB PUSH VAPID (OPCIONAL: por defecto usa las llaves del núcleo) ---
    // 'vapid_public_key'      => '',
    // 'vapid_private_key_pem' => '',
    // 'vapid_subject'         => 'mailto:notificaciones@tudominio.com',
];
