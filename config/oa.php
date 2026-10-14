<?php
/**
 * RVC-ONE (workspace.rvc.ac.th) integration — SSO login + User-sync API.
 *
 * Non-secret defaults live here (committed). Override any key per environment in
 * config/config.php under 'oa' => [...] (e.g. a local redirect_uri for testing).
 *
 * client_secret is NEVER stored in this file: set the OA_CLIENT_SECRET environment
 * variable, or 'oa' => ['client_secret' => '...'] in the gitignored config/config.php.
 * Read through App::oa() only.
 */
return [
    'authorize_url' => 'http://workspace.rvc.ac.th/oa/index.php',
    'verify_url'    => 'http://workspace.rvc.ac.th/oa/api/verify_token.php',
    'users_url'     => 'http://workspace.rvc.ac.th/oa/api/users.php',
    'client_id'     => 'arc',
    'client_secret' => '',
    // Must match the redirect_uri registered at RVC-ONE character for character.
    'redirect_uri'  => 'https://arch.rvc.ac.th/web/callback',

    'timeout'         => 10,    // seconds per HTTP request
    'connect_timeout' => 5,
    'sync_type'       => null,  // staff | student | all — null = every type the app is allowed
    'sync_limit'      => 500,   // users per page (1–1000)
    'sync_retries'    => 3,     // attempts per page for network errors / 5xx
];
