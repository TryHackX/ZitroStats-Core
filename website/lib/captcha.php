<?php
declare(strict_types=1);

// Only these fixed origins can receive a challenge token or verification secret.
const CAPTCHA_PROVIDERS = [
    'turnstile'=>['Cloudflare Turnstile','cf-turnstile','cf-turnstile-response','https://challenges.cloudflare.com/turnstile/v0/api.js','https://challenges.cloudflare.com/turnstile/v0/siteverify','https://challenges.cloudflare.com'],
    'hcaptcha'=>['hCaptcha','h-captcha','h-captcha-response','https://js.hcaptcha.com/1/api.js','https://api.hcaptcha.com/siteverify','https://hcaptcha.com https://*.hcaptcha.com'],
    'recaptcha'=>['Google reCAPTCHA v2','g-recaptcha','g-recaptcha-response','https://www.google.com/recaptcha/api.js','https://www.google.com/recaptcha/api/siteverify','https://www.google.com https://www.gstatic.com https://recaptcha.google.com'],
];

function captcha_options(): array
{
    $defaults=['provider'=>'turnstile','site'=>'','secret'=>'','admin'=>false,'player'=>false];
    $options=read_json_file(site_state_path('captcha.json'),$defaults,8)+$defaults;
    return isset(CAPTCHA_PROVIDERS[$options['provider']]) ? $options : $defaults;
}

// an outside provider is set up (its keys)
function captcha_provider_ready(): bool
{
    $options=captcha_options();
    return !empty($options['secret']) && !empty($options['site']);
}

// a role whose captcha is asked now although the settings do not ask it (an account with many wrong
// passwords, login_account_strained); only when a provider is set up. 7.7.0 (audit WWW-05): the policy of the page
// (lib/bootstrap.php send_csp) was set before the form asked for the captcha, without its provider, so the browser
// would refuse the widget: the policy is set again with the provider's origins while the page has not started.
function captcha_force(string $role): void
{
    $GLOBALS['ZS_CAPTCHA_FORCED'][$role]=true;
    $options=captcha_for($role);
    if ($options!==null && function_exists('send_csp') && !headers_sent()) send_csp(' '.CAPTCHA_PROVIDERS[$options['provider']][5]);
}

function captcha_for(string $role): ?array
{
    $options=captcha_options();
    if (!empty($GLOBALS['ZS_CAPTCHA_FORCED'][$role])) return !empty($options['secret']) && !empty($options['site']) ? $options : null;
    if ($role==='upload') return !empty($options['secret']) && !empty($options['site']) ? $options : null;
    if ($role==='report') return report_mode()!=='off' && !empty($options['secret']) && !empty($options['site']) ? $options : null;
    return empty($options[$role]) ? null : $options;
}

function captcha_save(): void
{
    $old=captcha_options();
    $provider=post_str('provider',16);
    if (!isset(CAPTCHA_PROVIDERS[$provider])) throw new InvalidArgumentException(t('captcha_config_error'));
    $site=post_str('sitekey',256);
    $secret=post_str('secretkey',512);
    if ($secret==='' && $site!=='' && $provider===$old['provider']) $secret=$old['secret'];
    $options=['provider'=>$provider,'site'=>$site,'secret'=>$secret,'admin'=>isset($_POST['protect_admin']),'player'=>isset($_POST['protect_player'])];
    // Paired keys also activate verification for reports and map uploads.
    $enabled=$options['admin'] || $options['player'] || $secret!=='' || $site!=='';
    if ($enabled && ($secret==='' || $site==='' || !player_steam_base_url() || !filter_var(ini_get('allow_url_fopen'),FILTER_VALIDATE_BOOLEAN)))
        throw new InvalidArgumentException(t('captcha_config_error'));
    $dir=realpath(dirname(site_state_path('captcha.json')));
    $roots=[realpath(ZS_ROOT),realpath($_SERVER['DOCUMENT_ROOT'] ?: ZS_ROOT)];
    foreach ($roots as $root) if (!$dir || ($root && ($dir===$root || str_starts_with($dir.DIRECTORY_SEPARATOR,$root.DIRECTORY_SEPARATOR))))
        throw new InvalidArgumentException(t('captcha_private'));
    write_site_file('captcha.json',json_encode($options,JSON_THROW_ON_ERROR));
}

function captcha_widget(string $role, bool $lazy=false): string
{
    $options=captcha_for($role);
    if (!$options) return '';
    [, $class, $field, $script] = CAPTCHA_PROVIDERS[$options['provider']];
    // The full widget in a box that keeps its place while it loads. Its theme follows the light or dark
    // mode of the page: Turnstile does that itself, app.js sets it for the others and picks the compact
    // size in a narrow form, before the provider's script (deferred after it) draws the widget. $lazy: the
    // form is folded in a <details>; app.js adds the provider's script when it opens (a closed one has no width).
    // data-field: hCaptcha writes its answer into two fields, its own and the one of reCAPTCHA.
    $turnstile=$options['provider']==='turnstile';
    return '<div class="captcha-box" data-field="'.$field.'"'.($lazy ? ' data-src="'.h($script).'"' : '').'><div class="'.h($class).'" data-sitekey="'.h($options['site']).'" data-theme="'
        .($turnstile ? 'auto' : 'light').'"'.($turnstile ? ' data-size="flexible"' : '').'></div></div>';
}

function captcha_valid(string $role): bool
{
    $options=captcha_for($role);
    if (!$options) return true;
    [, , $field, , $endpoint]=CAPTCHA_PROVIDERS[$options['provider']];
    $token=$_POST[$field] ?? null;
    if (!is_string($token) || $token==='' || strlen($token)>4096) return false;
    $body=['secret'=>$options['secret'],'response'=>$token];
    if ($options['provider']==='hcaptcha') $body['sitekey']=$options['site'];
    $context=stream_context_create(['http'=>['method'=>'POST','timeout'=>4,'follow_location'=>0,
        'header'=>"Content-Type: application/x-www-form-urlencoded\r\n",'content'=>http_build_query($body)]]);
    $reply=@file_get_contents($endpoint,false,$context,0,16384);
    $result=is_string($reply) ? json_decode($reply,true) : null;
    $host=parse_url((string)player_steam_base_url(),PHP_URL_HOST);
    return is_string($host) && ($result['success'] ?? false)===true && is_string($result['hostname'] ?? null)
        && strcasecmp($result['hostname'],$host)===0;
}

function captcha_settings_form(): string
{
    $options=captcha_options();
    $html='<section class="card"><h2>'.site_icon('admin').h(t('captcha_title')).'</h2><form class="form site-settings" method="post">'.csrf_field()
        .'<label>'.h(t('captcha_provider')).'<select name="provider">';
    foreach (CAPTCHA_PROVIDERS as $id=>$provider)
        $html.='<option value="'.$id.'"'.($options['provider']===$id?' selected':'').'>'.h($provider[0]).'</option>';
    $html.='</select></label><div class="settings-pair"><label>Site key<input name="sitekey" maxlength="256" value="'.h($options['site']).'"></label>'
        .'<label>Secret key<input type="password" name="secretkey" maxlength="512" autocomplete="new-password"></label></div><small>'.h(t('captcha_key_hint')).'</small>';
    foreach (['admin'=>'admin_login','player'=>'nav_account'] as $role=>$label) $html.='<label class="captcha-check"><input type="checkbox" name="protect_'.$role.'"'
        .($options[$role]?' checked':'').'> '.h(t($label)).'</label>';
    // 7.5.0: the password again (and the captcha when one is asked) for every change of the protection
    return $html.admin_reauth_guard().'<button name="action" value="captcha" class="primary">'.site_icon('save').h(t('captcha_save')).'</button></form></section>';
}
