<?php

/*
 * Подключение к базе данных.
 *
 * Значения берутся из файла .env в корне проекта (DB_HOST, DB_PORT,
 * DB_NAME, DB_USER, DB_PASS). Сам .env в репозиторий не попадает,
 * образец — .env.example.
 *
 * Этот файл трогать не нужно: правится только .env.
 */

return [
    'base.db.type' => 'mysql.name',

    'db.settings.list' => [

        'mysql.name' => [
            'mysql:host=' . env('DB_HOST', 'localhost'),
            'port=' . env('DB_PORT', '3306'),
            'dbname=' . env('DB_NAME', 'myblog'),
            'charset=utf8mb4',
            'user' => (string) env('DB_USER', 'root'),
            'pass' => (string) env('DB_PASS', ''),
            'options' => [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ],
        ],

    ]];
