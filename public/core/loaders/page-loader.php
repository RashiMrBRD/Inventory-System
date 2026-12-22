<?php
/**
 * Stealth Page Loader - Complete view-source protection with preloading
 * 
 * This script creates a completely blank page that preloads all resources
 * before showing any content. No HTML is visible during loading.
 */

// CRITICAL: Suppress errors and set Content-Type BEFORE any other code
// This prevents PHP warnings from corrupting the JavaScript output
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_STRICT);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

// Set JavaScript content type FIRST before any other output
header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

// Error handler to ensure JavaScript output on errors
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    $msg = addslashes($errstr);
    echo "console.error('[page-loader] PHP Error: {$msg} in {$errfile}:{$errline}');";
    return true;
});

// Load app config with error handling
$configPath = __DIR__ . '/../../../config/app.php';
if (!file_exists($configPath)) {
    echo "(function(){console.error('[page-loader] Config file not found at: {$configPath}');document.body.innerHTML='<div style=\"padding:20px;font-family:monospace;text-align:center;\"><h1>Configuration Error</h1><p>Config file not found</p></div>';})();";
    exit;
}

try {
    $appConfig = require $configPath;
} catch (Exception $e) {
    $msg = addslashes($e->getMessage());
    echo "(function(){console.error('[page-loader] Config load error: {$msg}');document.body.innerHTML='<div style=\"padding:20px;font-family:monospace;text-align:center;\"><h1>Configuration Error</h1><p>{$msg}</p></div>';})();";
    exit;
}

$host = $_SERVER['HTTP_HOST'] ?? '';

// Check if host is allowed using centralized configuration
if (!isHostAllowed($host, $appConfig['security']['access_control'])) {
    // Return JavaScript error (since this is loaded as a script)
    $errorJs = 'Access Denied: You do not have permission to access this resource.';
    echo "(function(){document.open();document.write('<!DOCTYPE html><html><head><meta charset=\"UTF-8\"><title>Access Denied</title><style>*{margin:0;padding:0;box-sizing:border-box}body{background:#f4f6f9;font-family:monospace;min-height:100vh;display:flex;align-items:center;justify-content:center}.card{background:#fff;border:1px solid rgba(220,38,38,.2);border-radius:20px;padding:40px;text-align:center;max-width:400px}.icon{font-size:48px;margin-bottom:16px}.title{font-size:24px;font-weight:700;color:#dc2626;margin-bottom:8px}.msg{color:#666}</style></head><body><div class=\"card\"><div class=\"icon\">🔒</div><div class=\"title\">Access Denied</div><div class=\"msg\">{$errorJs}</div></div></body></html>');document.close();})();";
    exit;
}

$hostOnly = parse_url('http://' . $host, PHP_URL_HOST) ?: $host;
$isDemoDomain = (bool)($appConfig['security']['demo_mode'] ?? false);

// Get variables from URL parameters
$error = $_GET['error'] ?? '';
$isFirstRun = ($_GET['isFirstRun'] ?? 'false') === 'true';

// Read config values directly from file (not from URL params to avoid caching issues)
$allowRegistration = $appConfig['security']['allow_registration'] ?? false;
$allowInvitations = $appConfig['security']['allow_invitations'] ?? false;

// Get CSRF token from cookie
$csrfToken = $_COOKIE['csrf_token'] ?? '';

// Serialize values as JavaScript string literals. The page loader emits executable JS.
$errorJs = json_encode((string)$error, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
$csrfTokenJs = json_encode((string)$csrfToken, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

// The stealth loading JavaScript (will be encrypted)
$jsCode = "(function(){'use strict';console.log('[Page-Loader] Starting...');var isFirstRun=" . ($isFirstRun ? 'true' : 'false') . ";var isDemoDomain=" . ($isDemoDomain ? 'true' : 'false') . ";var allowRegistration=" . ($allowRegistration ? 'true' : 'false') . ";var allowInvitations=" . ($allowInvitations ? 'true' : 'false') . ";var csrfToken=" . $csrfTokenJs . ";if(typeof window.debugLog==='function'){window.debugLog('[Page-Loader] allowRegistration:',allowRegistration);}if(typeof window.debugLog==='function'){window.debugLog('[Page-Loader] allowInvitations:',allowInvitations);}var error=" . $errorJs . ";var loadTimeout=null;function preloadResources(){console.log('[Page-Loader] preloadResources called');var resources=[{type:'css',url:'css-loader?files=core.css,components.css,utilities.css,login-page.css'},{type:'css',url:'font-loader'}];var loaded=0;var total=resources.length;console.log('[Page-Loader] Loading',total,'resources');function checkLoaded(){loaded++;console.log('[Page-Loader] Resource loaded',loaded,'of',total);if(loaded===total){console.log('[Page-Loader] All resources loaded, calling createPage');createPage();}}resources.forEach(function(resource){if(resource.type==='css'){var link=document.createElement('link');link.rel='preload';link.as='style';link.href=resource.url;link.onload=function(){var styleLink=document.createElement('link');styleLink.rel='stylesheet';styleLink.href=resource.url;document.head.appendChild(styleLink);console.log('[Page-Loader] CSS loaded:',resource.url);checkLoaded();};link.onerror=function(){console.error('[Page-Loader] Failed to load:',resource.url);checkLoaded();};document.head.appendChild(link);}});loadTimeout=setTimeout(function(){console.warn('[Page-Loader] CSS loading timeout, showing page anyway');createPage();},5000);}function createPage(){console.log('[Page-Loader] createPage called');if(loadTimeout)clearTimeout(loadTimeout);console.log('[Page-Loader] Setting visibility to visible');document.documentElement.style.visibility='visible';}preloadResources();})();";

// Inject CSRF tokens into dynamically created POST forms without dynamic JavaScript evaluation.
$csrfInjectionCode = <<<'JS'
(function(){
'use strict';
function readCookie(name){
var parts=('; '+document.cookie).split('; '+name+'=');
return parts.length===2?parts.pop().split(';').shift():'';
}
function injectCsrfFields(){
try{
var token=readCookie('csrf_token');
if(!token){return;}
var forms=document.getElementsByTagName('form');
for(var i=0;i<forms.length;i++){
var form=forms[i];
var method=(form.getAttribute('method')||form.method||'').toString().toUpperCase();
if(method!=='POST'||form.querySelector('input[name="csrf_token"]')){continue;}
var input=document.createElement('input');
input.type='hidden';
input.name='csrf_token';
input.value=token;
form.insertBefore(input,form.firstChild);
}
}catch(error){console.error('CSRF form injection failed');}
}
injectCsrfFields();
if(typeof MutationObserver!=='undefined'){
var observer=new MutationObserver(injectCsrfFields);
observer.observe(document.documentElement||document.body,{childList:true,subtree:true});
setTimeout(function(){try{observer.disconnect();}catch(error){}},5000);
}
})();
JS;

header('Content-Type: application/javascript; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
echo $jsCode . "\n" . $csrfInjectionCode;
?>
