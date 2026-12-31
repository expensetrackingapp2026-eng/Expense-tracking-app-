<?php
/**
 * Splash screen — branded launch screen for the app (also handy as the entry
 * point of a WebView/PWA wrapper). Forwards to the dashboard when signed in,
 * otherwise to the login page.
 *
 * index.php intentionally keeps its instant 302 redirect; this screen is the
 * visual entry point at splash.php.
 */
require_once __DIR__ . '/config/database.php';

$next = !empty($_SESSION['user_id']) ? Security::postLoginUrl() : 'login.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#141A0E">
<title>Expense Tracker</title>
<link href="assets/css/style.css" rel="stylesheet">
<meta http-equiv="refresh" content="1.4;url=<?php echo $next; ?>">
<style>
  html, body { height: 100%; }
  body.splash {
    display: grid;
    place-items: center;
    margin: 0;
    background: radial-gradient(900px 600px at 50% -10%, rgba(198, 242, 78, 0.12), transparent 65%), var(--bg-primary);
  }
  .splash-inner { text-align: center; padding: 2rem; }
  .splash-mark {
    width: 84px; height: 84px; margin: 0 auto 1.15rem;
    border-radius: 24px;
    display: grid; place-items: center;
    background: var(--accent);
    color: var(--accent-ink);
    font-family: var(--font-display);
    font-weight: 800; font-size: 2rem;
    box-shadow: 0 18px 50px rgba(198, 242, 78, 0.25);
    animation: splashPop .7s var(--ease) both;
  }
  .splash-title {
    font-family: var(--font-display);
    font-weight: 800;
    letter-spacing: -0.03em;
    font-size: clamp(1.6rem, 6vw, 2.1rem);
    color: var(--text-primary);
    animation: splashFade .7s .1s var(--ease) both;
  }
  .splash-title span { color: var(--accent); }
  .splash-sub {
    color: var(--text-secondary);
    font-size: .85rem;
    margin-top: .35rem;
    animation: splashFade .7s .2s var(--ease) both;
  }
  .splash-bar {
    width: 132px; height: 3px; border-radius: 99px;
    background: rgba(233, 241, 221, 0.12);
    margin: 1.6rem auto 0; overflow: hidden;
    animation: splashFade .7s .3s var(--ease) both;
  }
  .splash-bar i {
    display: block; height: 100%; width: 40%;
    border-radius: inherit;
    background: var(--accent);
    animation: splashLoad 1.2s var(--ease) infinite;
  }
  .splash-skip {
    display: inline-block; margin-top: 1.4rem;
    color: var(--text-tertiary); font-size: .78rem; text-decoration: none;
  }
  .splash-skip:hover { color: var(--accent); }
  @keyframes splashPop { from { opacity: 0; transform: translateY(10px) scale(.9); } to { opacity: 1; transform: none; } }
  @keyframes splashFade { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
  @keyframes splashLoad { 0% { transform: translateX(-120%); } 100% { transform: translateX(340%); } }
</style>
</head>
<body class="splash">
  <div class="splash-inner">
    <div class="splash-mark">₹</div>
    <div class="splash-title">Expense<span>Tracker</span></div>
    <div class="splash-sub">Spend with intention. Save with confidence.</div>
    <div class="splash-bar"><i></i></div>
    <a class="splash-skip" href="<?php echo $next; ?>">Continue →</a>
  </div>
  <script>setTimeout(function () { window.location.replace('<?php echo $next; ?>'); }, 1400);</script>
</body>
</html>
