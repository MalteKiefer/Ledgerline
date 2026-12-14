<?php

declare(strict_types=1);

return [
    // Login
    'login_title' => 'Вход',
    'login_subtitle' => 'Храните файлы, фотографии и встречи в своём личном облаке.',
    'email' => 'Эл. почта',
    'password' => 'Пароль аккаунта',
    'remember' => 'Оставаться в системе',
    'sign_in' => 'Войти',
    'forgot' => 'Забыли пароль?',
    'no_account' => 'Ещё нет аккаунта?',
    'register_link' => 'Создать',

    // Register
    'register_title' => 'Создать аккаунт',
    'name' => 'Имя',
    'password_confirm' => 'Подтвердите пароль',
    'create_account' => 'Создать аккаунт',
    'have_account' => 'Уже есть аккаунт?',
    'login_link' => 'Войти',

    // Forgot / reset password
    'forgot_title' => 'Сброс пароля',
    'forgot_intro' => 'Введите эл. почту — мы пришлём ссылку для сброса.',
    'send_link' => 'Отправить ссылку',
    'reset_link_sent' => 'Если такая почта есть, ссылка уже в пути.',
    'mail_disabled' => 'Отправка почты не настроена. Попросите администратора сбросить пароль или выполните на сервере: php artisan user:set-password <email>',
    'back_to_login' => 'Назад ко входу',
    'reset_title' => 'Выберите новый пароль',
    'reset_button' => 'Сбросить пароль',

    // Email verification
    'verify_title' => 'Подтвердите эл. почту',
    'verify_intro' => 'Мы отправили ссылку для подтверждения на вашу почту. Перейдите по ней, чтобы завершить вход.',
    'verify_resend' => 'Отправить письмо ещё раз',
    'verify_sent' => 'Новая ссылка для подтверждения отправлена.',
    'sign_out' => 'Выйти',

    // Two-factor
    'twofa_title' => 'Двухфакторная аутентификация',
    'twofa_intro' => 'Введите 6-значный код из приложения-аутентификатора.',
    'twofa_code' => 'Код аутентификации',
    'twofa_recovery' => 'Код восстановления',
    'twofa_use_recovery' => 'Использовать код восстановления',
    'twofa_use_code' => 'Использовать код аутентификации',
    'twofa_verify' => 'Подтвердить',

    // Confirm password
    'confirm_title' => 'Подтвердите пароль',
    'confirm_intro' => 'Пожалуйста, подтвердите пароль, чтобы продолжить.',
    'confirm_button' => 'Подтвердить',

    // Invite / reset link (mail-independent)
    'invite_title' => 'Задайте пароль',
    'invite_subtitle' => 'Выберите пароль для :email.',
    'invite_purpose' => 'Это приглашение даёт доступ к этому экземпляру Ledgerline. Задайте пароль аккаунта. После входа выберите отдельную парольную фразу для зашифрованного хранилища.',
    'invite_password_hint' => 'Не менее 12 символов.',
    'invite_button' => 'Задать пароль и войти',
    'invite_invalid' => 'Эта ссылка недействительна, истекла или уже использована.',
    'reset_account' => 'Сбросить пароль аккаунта',
    'reset_mail_line' => ':name отправил ссылку для сброса пароля аккаунта на :host. Парольная фраза хранилища не изменится.',
    'reset_mail_subject' => 'Смена пароля аккаунта на :host',
    'invite_mail_subject' => 'Приглашение в :host',
    'invite_mail_greeting' => 'Здравствуйте!',
    'invite_mail_line' => ':name предоставил доступ к :host. Задайте пароль аккаунта. Парольная фраза хранилища остаётся отдельной.',
    'invite_mail_action' => 'Задать пароль',
    'invite_mail_expires' => 'Срок действия ссылки истекает :time.',
];
