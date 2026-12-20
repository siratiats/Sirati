<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>سيرتي | Siratie</title>
<link rel="icon" type="image/png" href="{{ asset('images/logo.png') }}">
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Sans+Arabic:wght@300;400;500;600;700&family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root {
    --teal:       #00A898;
    --teal-dark:  #007A6F;
    --teal-glow:  #00A89833;
    --navy:       #0D1B2A;
    --navy-mid:   #132236;
    --navy-card:  #1A2E42;
    --amber:      #F5A623;
    --white:      #FFFFFF;
    --offwhite:   #F0F4F8;
    --muted:      #8AA3BA;
    --font-ar:    'IBM Plex Sans Arabic', sans-serif;
    --font-en:    'Inter', sans-serif;

    /* ── THEME TOKENS (default = dark) ── */
    --bg:           var(--navy);
    --bg-mid:       var(--navy-mid);
    --bg-card:      var(--navy-card);
    --bg-footer:    #080F18;
    --text-main:    var(--white);
    --text-muted:   var(--muted);
    --border-soft:  rgba(0,168,152,0.12);
    --border-med:   rgba(0,168,152,0.15);
    --nav-bg:       rgba(13,27,42,0.85);
    --shadow-soft:  rgba(0,0,0,0.3);
    --grid-line:    rgba(0,168,152,0.06);
    --btn-store-bg: var(--white);
    --btn-store-fg: var(--navy);
  }

  /* ── LIGHT MODE TOKENS ── */
  body.light {
    --bg:           #F6F9FB;
    --bg-mid:       #EEF3F6;
    --bg-card:      #FFFFFF;
    --bg-footer:    #E9EEF2;
    --text-main:    #0D1B2A;
    --text-muted:   #5B7385;
    --border-soft:  rgba(0,168,152,0.18);
    --border-med:   rgba(0,168,152,0.22);
    --nav-bg:       rgba(255,255,255,0.85);
    --shadow-soft:  rgba(13,27,42,0.08);
    --grid-line:    rgba(0,168,152,0.08);
    --btn-store-bg: #0D1B2A;
    --btn-store-fg: #FFFFFF;
  }

  *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

  html { scroll-behavior: smooth; }

  body {
    font-family: var(--font-ar);
    background: var(--bg);
    color: var(--text-main);
    overflow-x: hidden;
    direction: rtl;
    transition: background 0.35s ease, color 0.35s ease;
  }

  body.en {
    font-family: var(--font-en);
    direction: ltr;
  }

  /* ── NAV ── */
  nav {
    position: fixed; top: 0; right: 0; left: 0; z-index: 100;
    display: flex; align-items: center; justify-content: space-between;
    padding: 18px 40px;
    background: var(--nav-bg);
    backdrop-filter: blur(14px);
    border-bottom: 1px solid var(--border-med);
    transition: background 0.3s;
  }

  .nav-right {
    display: flex; align-items: center; gap: 10px;
  }

  .nav-logo {
    display: flex; align-items: center; gap: 12px;
    text-decoration: none;
  }
  .nav-logo img { width: 44px; height: 44px; border-radius: 10px; }
  .nav-logo span {
    font-size: 1.3rem; font-weight: 700; color: var(--text-main);
    letter-spacing: 0.5px;
  }
  body.en .nav-logo span { font-family: var(--font-en); }

  .lang-toggle {
    background: transparent;
    border: 1.5px solid var(--teal);
    color: var(--teal);
    padding: 7px 20px;
    border-radius: 20px;
    font-size: 0.85rem; font-weight: 600;
    cursor: pointer;
    transition: background 0.2s, color 0.2s;
    font-family: var(--font-en);
    letter-spacing: 0.5px;
  }
  .lang-toggle:hover { background: var(--teal); color: var(--white); }

  /* ── THEME TOGGLE ── */
  .theme-toggle {
    display: flex; align-items: center; justify-content: center;
    width: 34px; height: 34px;
    background: transparent;
    border: 1.5px solid var(--teal);
    color: var(--teal);
    border-radius: 50%;
    cursor: pointer;
    transition: background 0.2s, color 0.2s, transform 0.3s;
    flex-shrink: 0;
  }
  .theme-toggle:hover { background: var(--teal); color: var(--white); transform: rotate(15deg); }
  .theme-toggle svg { width: 18px; height: 18px; }
  .theme-toggle .icon-sun { display: none; }
  .theme-toggle .icon-moon { display: block; }
  body.light .theme-toggle .icon-sun { display: block; }
  body.light .theme-toggle .icon-moon { display: none; }

  /* ── HERO ── */
  .hero {
    min-height: 100vh;
    display: flex; flex-direction: column;
    align-items: center; justify-content: center;
    text-align: center;
    padding: 120px 24px 80px;
    position: relative;
    overflow: hidden;
  }

  /* animated mesh background */
  .hero::before {
    content: '';
    position: absolute; inset: 0;
    background:
      radial-gradient(ellipse 60% 50% at 50% 30%, rgba(0,168,152,0.18) 0%, transparent 70%),
      radial-gradient(ellipse 40% 40% at 80% 80%, rgba(245,166,35,0.07) 0%, transparent 60%);
    pointer-events: none;
  }

  /* subtle grid lines */
  .hero::after {
    content: '';
    position: absolute; inset: 0;
    background-image:
      linear-gradient(var(--grid-line) 1px, transparent 1px),
      linear-gradient(90deg, var(--grid-line) 1px, transparent 1px);
    background-size: 60px 60px;
    pointer-events: none;
    mask-image: radial-gradient(ellipse 80% 80% at 50% 50%, black 30%, transparent 100%);
  }

  .hero-logo {
    width: 110px; height: 110px;
    border-radius: 26px;
    box-shadow: 0 0 60px var(--teal-glow), 0 20px 40px rgba(0,0,0,0.4);
    margin-bottom: 32px;
    animation: floatLogo 4s ease-in-out infinite;
    position: relative; z-index: 1;
  }
  @keyframes floatLogo {
    0%,100% { transform: translateY(0); }
    50% { transform: translateY(-10px); }
  }

  .hero-tagline {
    font-size: clamp(0.85rem, 2vw, 1rem);
    font-weight: 500;
    color: var(--teal);
    letter-spacing: 3px;
    text-transform: uppercase;
    margin-bottom: 20px;
    position: relative; z-index: 1;
  }
  body.en .hero-tagline { font-family: var(--font-en); }

  .hero-headline {
    font-size: clamp(2rem, 5vw, 3.6rem);
    font-weight: 700;
    line-height: 1.35;
    color: var(--text-main);
    max-width: 780px;
    margin-bottom: 28px;
    position: relative; z-index: 1;
  }
  body.en .hero-headline { font-family: var(--font-en); line-height: 1.25; }

  .hero-headline .accent { color: var(--teal); }

  .hero-sub {
    font-size: clamp(1rem, 2vw, 1.15rem);
    color: var(--text-muted);
    font-weight: 400;
    max-width: 560px;
    line-height: 1.8;
    margin-bottom: 48px;
    position: relative; z-index: 1;
  }

  .hero-cta {
    display: flex; gap: 16px; flex-wrap: wrap;
    justify-content: center;
    position: relative; z-index: 1;
  }

  .btn-store {
    display: flex; align-items: center; gap: 12px;
    background: var(--btn-store-bg);
    color: var(--btn-store-fg);
    padding: 14px 28px;
    border-radius: 14px;
    text-decoration: none;
    font-weight: 600;
    font-size: 0.95rem;
    font-family: var(--font-en);
    transition: transform 0.2s, box-shadow 0.2s, background 0.3s, color 0.3s;
    box-shadow: 0 4px 20px var(--shadow-soft);
  }
  .btn-store:hover { transform: translateY(-3px); box-shadow: 0 8px 30px rgba(0,168,152,0.25); }
  .btn-store svg { width: 22px; height: 22px; flex-shrink: 0; }

  .btn-store.android {
    background: var(--teal);
    color: var(--white);
  }

  /* scroll indicator */
  .scroll-hint {
    position: absolute; bottom: 36px;
    display: flex; flex-direction: column; align-items: center;
    gap: 8px; color: var(--text-muted); font-size: 0.78rem;
    animation: bounce 2s ease-in-out infinite;
    z-index: 1;
  }
  .scroll-hint svg { width: 20px; opacity: 0.5; }
  @keyframes bounce { 0%,100%{transform:translateY(0)} 50%{transform:translateY(6px)} }

  /* ── ABOUT ── */
  .section {
    padding: 100px 24px;
    max-width: 1100px;
    margin: 0 auto;
  }

  .section-label {
    display: inline-block;
    font-size: 0.78rem;
    font-weight: 600;
    letter-spacing: 3px;
    text-transform: uppercase;
    color: var(--teal);
    border: 1px solid rgba(0,168,152,0.3);
    padding: 5px 14px;
    border-radius: 20px;
    margin-bottom: 20px;
    font-family: var(--font-en);
  }

  .section-title {
    font-size: clamp(1.6rem, 4vw, 2.4rem);
    font-weight: 700;
    color: var(--text-main);
    line-height: 1.4;
    margin-bottom: 20px;
    max-width: 680px;
  }

  .section-body {
    font-size: 1.05rem;
    color: var(--text-muted);
    line-height: 1.9;
    max-width: 680px;
  }

  /* ── SERVICES ── */
  .services-wrap { background: var(--bg-mid); transition: background 0.35s ease; }
  .services-inner {
    padding: 100px 24px;
    max-width: 1100px;
    margin: 0 auto;
  }

  .services-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 24px;
    margin-top: 56px;
  }

  .service-card {
    background: var(--bg-card);
    border: 1px solid var(--border-soft);
    border-radius: 20px;
    padding: 36px 28px;
    position: relative;
    overflow: hidden;
    transition: transform 0.3s, border-color 0.3s, box-shadow 0.3s, background 0.35s ease;
  }
  .service-card::before {
    content: '';
    position: absolute; top: 0; right: 0;
    width: 80px; height: 80px;
    background: radial-gradient(circle, var(--teal-glow) 0%, transparent 70%);
    border-radius: 50%;
    transform: translate(20px, -20px);
    pointer-events: none;
  }
  .service-card:hover {
    transform: translateY(-6px);
    border-color: rgba(0,168,152,0.4);
    box-shadow: 0 20px 40px var(--shadow-soft), 0 0 30px var(--teal-glow);
  }

  .service-icon {
    font-size: 2.4rem;
    margin-bottom: 20px;
    display: block;
  }

  .service-title {
    font-size: 1.15rem;
    font-weight: 700;
    color: var(--text-main);
    margin-bottom: 12px;
  }

  .service-desc {
    font-size: 0.92rem;
    color: var(--text-muted);
    line-height: 1.75;
  }

  /* ── SOCIAL ── */
  .social-wrap { padding: 100px 24px; max-width: 1100px; margin: 0 auto; }

  .social-grid {
    display: flex; flex-wrap: wrap; gap: 16px;
    margin-top: 48px; justify-content: flex-start;
  }

  .social-card {
    display: flex; align-items: center; gap: 14px;
    background: var(--bg-card);
    border: 1px solid var(--border-soft);
    border-radius: 16px;
    padding: 18px 28px;
    text-decoration: none;
    color: var(--text-main);
    font-size: 0.95rem;
    font-weight: 500;
    transition: transform 0.2s, border-color 0.2s, box-shadow 0.2s, background 0.35s ease;
    flex: 0 0 auto;
    font-family: var(--font-en);
  }
  .social-card svg { width: 24px; height: 24px; flex-shrink: 0; }
  .social-card:hover {
    transform: translateY(-4px);
    border-color: var(--teal);
    box-shadow: 0 10px 30px rgba(0,168,152,0.15);
  }

  /* ── DOWNLOAD CTA ── */
  .download-wrap {
    background: linear-gradient(135deg, var(--teal-dark) 0%, var(--teal) 60%, #00C4B3 100%);
    position: relative; overflow: hidden;
  }
  .download-wrap::before {
    content: '';
    position: absolute; inset: 0;
    background-image:
      linear-gradient(rgba(255,255,255,0.05) 1px, transparent 1px),
      linear-gradient(90deg, rgba(255,255,255,0.05) 1px, transparent 1px);
    background-size: 40px 40px;
    pointer-events: none;
  }
  .download-inner {
    padding: 90px 24px;
    max-width: 900px;
    margin: 0 auto;
    text-align: center;
    position: relative; z-index: 1;
  }
  .download-inner h2 {
    font-size: clamp(1.6rem, 4vw, 2.4rem);
    font-weight: 700; color: var(--white);
    margin-bottom: 16px;
  }
  .download-inner p {
    color: rgba(255,255,255,0.85);
    font-size: 1.05rem; margin-bottom: 44px;
    max-width: 520px; margin-left: auto; margin-right: auto;
    line-height: 1.8;
  }
  .download-btns {
    display: flex; gap: 16px; flex-wrap: wrap;
    justify-content: center;
  }
  .btn-dl {
    display: flex; align-items: center; gap: 12px;
    padding: 16px 32px;
    border-radius: 14px;
    text-decoration: none;
    font-weight: 700;
    font-size: 1rem;
    font-family: var(--font-en);
    transition: transform 0.2s, box-shadow 0.2s;
    box-shadow: 0 4px 20px rgba(0,0,0,0.25);
  }
  .btn-dl svg { width: 24px; height: 24px; flex-shrink: 0; }
  .btn-dl.ios { background: var(--navy); color: var(--white); }
  .btn-dl.android { background: var(--white); color: var(--navy); }
  .btn-dl:hover { transform: translateY(-4px); box-shadow: 0 10px 30px rgba(0,0,0,0.3); }

  /* ── FOOTER ── */
  footer {
    background: var(--bg-footer);
    padding: 48px 24px;
    text-align: center;
    border-top: 1px solid var(--border-soft);
    transition: background 0.35s ease;
  }
  footer p { color: var(--text-muted); font-size: 0.88rem; line-height: 1.8; }
  footer .teal { color: var(--teal); }

  /* ── DIVIDER ── */
  .divider {
    width: 60px; height: 3px;
    background: var(--teal);
    border-radius: 2px;
    margin: 24px 0;
  }
  body:not(.en) .divider { margin-right: 0; }
  body.en .divider { margin-left: 0; }

  /* ── FADE IN ── */
  .fade-in {
    opacity: 0; transform: translateY(30px);
    transition: opacity 0.7s ease, transform 0.7s ease;
  }
  .fade-in.visible { opacity: 1; transform: translateY(0); }

  /* ── MOBILE ── */
  @media (max-width: 640px) {
    nav { padding: 14px 20px; }
    .nav-right { gap: 8px; }
    .hero { padding: 100px 20px 70px; }
    .section, .social-wrap { padding: 70px 20px; }
    .services-inner { padding: 70px 20px; }
    .btn-store { padding: 12px 20px; font-size: 0.88rem; }
    .services-grid { grid-template-columns: 1fr; }
    .social-grid { flex-direction: column; }
    .social-card { width: 100%; }
  }

  /* ── HIDDEN LANG ── */
  .ar { display: block; }
  .en-text { display: none; }
  body.en .ar { display: none; }
  body.en .en-text { display: block; }

  /* inline spans */
  span.ar { display: inline; }
  span.en-text { display: none; }
  body.en span.ar { display: none; }
  body.en span.en-text { display: inline; }
</style>
</head>
<body>

<!-- NAV -->
<nav>
  <a href="#" class="nav-logo">
    <img id="nav-logo-img" src="{{ asset('images/logo.png') }}" alt="سيرتي">
    <span class="ar">سيرتي</span>
    <span class="en-text">Siratie</span>
  </a>
  <div class="nav-right">
    <button class="theme-toggle" type="button" id="themeBtn" aria-label="تبديل المظهر">
      <svg class="icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.79A9 9 0 1111.21 3 7 7 0 0021 12.79z"/></svg>
      <svg class="icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="5"/><path d="M12 1v2M12 21v2M4.22 4.22l1.42 1.42M18.36 18.36l1.42 1.42M1 12h2M21 12h2M4.22 19.78l1.42-1.42M18.36 5.64l1.42-1.42"/></svg>
    </button>
    <button class="lang-toggle" type="button" id="langBtn" aria-label="Switch language to English">EN</button>
  </div>
</nav>

<!-- HERO -->
<section class="hero">
  <img id="hero-logo" src="{{ asset('images/logo.png') }}" alt="سيرتي" class="hero-logo">
  <p class="hero-tagline">
    <span class="ar">منصة المسار المهني</span>
    <span class="en-text">Career Development Platform</span>
  </p>
  <h1 class="hero-headline">
    <span class="ar">عندما تسعى لتطوير مسارك المهني،<br>لا بد أن تمر على <span class="accent">محطتنا.</span></span>
    <span class="en-text">When you seek to develop your career,<br>you must pass through <span class="accent">our station.</span></span>
  </h1>
  <p class="hero-sub">
    <span class="ar">سيرتي، منصتك المتكاملة لبناء سيرتك الذاتية، وتحليلها، واستكشاف فرص العمل في السوق الخليجي.</span>
    <span class="en-text">Siratie, your all-in-one platform for building your CV, analyzing it, and discovering job opportunities across the Gulf market.</span>
  </p>
  <div class="hero-cta">
    <a href="{{ config('services.mobile_links.ios_app_store_url') }}" class="btn-store" target="_blank" rel="noopener noreferrer">
      <svg viewBox="0 0 24 24" fill="currentColor"><path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.8-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M13 3.5c.73-.83 1.94-1.46 2.94-1.5.13 1.17-.34 2.35-1.04 3.19-.69.85-1.83 1.51-2.95 1.42-.15-1.15.41-2.35 1.05-3.11z"/></svg>
      <div>
        <div style="font-size:0.7rem;opacity:0.7;font-weight:400">Download on the</div>
        <div style="font-size:1rem;font-weight:700">App Store</div>
      </div>
    </a>
    <a href="{{ config('services.mobile_links.android_play_url') }}" class="btn-store android" target="_blank" rel="noopener noreferrer">
      <svg viewBox="0 0 24 24" fill="currentColor"><path d="M3.18 23.76c.3.17.66.2.99.06l12.46-7.2-2.63-2.63-10.82 9.77zm-1.12-20.9C2.03 3.1 2 3.34 2 3.58v16.84c0 .24.03.48.06.7l10.9-10.9-10.9-10.36zM20.43 10.5l-2.78-1.61-2.98 2.98 2.98 2.98 2.8-1.62c.8-.46.8-1.67-.02-2.13zM4.17.24C3.84.1 3.48.13 3.18.3L14.02 10.3 16.65 7.7 4.17.24z"/></svg>
      <div>
        <div style="font-size:0.7rem;opacity:0.85;font-weight:400">Get it on</div>
        <div style="font-size:1rem;font-weight:700">Google Play</div>
      </div>
    </a>
  </div>
  <div class="scroll-hint">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M7 10l5 5 5-5"/></svg>
    <span class="ar" style="font-size:0.75rem">اكتشف أكثر</span>
    <span class="en-text" style="font-size:0.75rem">Discover more</span>
  </div>
</section>

<!-- ABOUT -->
<section id="about">
  <div class="section fade-in">
    <span class="section-label">
      <span class="ar">من نحن:</span>
      <span class="en-text">About Us:</span>
    </span>
    <div class="divider"></div>
    <h2 class="section-title">
      <span class="ar">منصة إلكترونية متخصصة في تطوير مسارك المهني</span>
      <span class="en-text">A digital platform specialized in developing your professional career</span>
    </h2>
    <p class="section-body">
      <span class="ar">سيرتي، منصة إلكترونية متخصصة في تطوير المسار المهني، نقدم مجموعة متكاملة من الخدمات التي تجمع بين الذكاء التقني وفهم متطلبات سوق العمل في المملكة العربية السعودية والخليج. نؤمن بأن كل محترف يستحق أدوات احترافية تفتح له الأبواب.</span>
      <span class="en-text">Siratie is a digital platform specialized in career development, offering an integrated suite of services that combine technical intelligence with a deep understanding of the job market in Saudi Arabia and the Gulf. We believe every professional deserves the right tools to open doors.</span>
    </p>
  </div>
</section>

<!-- SERVICES -->
<div class="services-wrap">
  <div class="services-inner">
    <div class="fade-in">
      <span class="section-label">
        <span class="ar">خدماتنا:</span>
        <span class="en-text">Our Services:</span>
      </span>
      <div class="divider"></div>
      <h2 class="section-title">
        <span class="ar">كل ما تحتاجه لمسارك المهني في مكان واحد</span>
        <span class="en-text">Everything you need for your career, in one place</span>
      </h2>
    </div>
    <div class="services-grid">

      <div class="service-card fade-in" style="transition-delay:0.1s">
        <span class="service-icon">📂</span>
        <h3 class="service-title">
          <span class="ar">بناء السيرة الذاتية الاحترافية</span>
          <span class="en-text">Professional CV Builder</span>
        </h3>
        <p class="service-desc">
          <span class="ar">نساعدك في إنشاء سيرة ذاتية وفق المعايير الدولية، مُهيَّأة للنجاح في الأنظمة الآلية لفرز السير الذاتية (Applicant Tracking System)، مع إمكانية التعديل عليها لاحقاً.</span>
          <span class="en-text">We help you create a CV to international standards, optimized for Applicant Tracking Systems, with the ability to edit it at any time.</span>
        </p>
      </div>

      <div class="service-card fade-in" style="transition-delay:0.2s">
        <span class="service-icon">📈</span>
        <h3 class="service-title">
          <span class="ar">تحليل السيرة الذاتية</span>
          <span class="en-text">CV Analysis</span>
        </h3>
        <p class="service-desc">
          <span class="ar">نحلّل سيرتك الذاتية ونكشف نقاط ضعفها أمام الأنظمة الآلية لفرز السير الذاتية (ATS)، ونقدم توصيات عملية لاجتياز الفرز الآلي الذي تعتمده الشركات الكبرى.</span>
          <span class="en-text">We analyze your CV and reveal its weaknesses against Applicant Tracking Systems, offering practical recommendations to pass automated screening used by top companies.</span>
        </p>
      </div>

      <div class="service-card fade-in" style="transition-delay:0.3s">
        <span class="service-icon">💼</span>
        <h3 class="service-title">
          <span class="ar">فرص العمل</span>
          <span class="en-text">Job Opportunities</span>
        </h3>
        <p class="service-desc">
          <span class="ar">نوفر قاعدة محدّثة من الوظائف في المملكة العربية السعودية، تشمل الجهات الحكومية والقطاع الخاص.</span>
          <span class="en-text">We provide an updated database of jobs in Saudi Arabia, covering both government entities and the private sector.</span>
        </p>
      </div>

      <div class="service-card fade-in" style="transition-delay:0.4s">
        <span class="service-icon">📚</span>
        <h3 class="service-title">
          <span class="ar">التعليم والتوجيه المهني</span>
          <span class="en-text">Education & Career Guidance</span>
        </h3>
        <p class="service-desc">
          <span class="ar">نقدم محتوى تعليمياً مستمراً وإرشاداً متخصصاً لمساعدتك في بناء مسارك المهني وتطويره نحو الأفضل.</span>
          <span class="en-text">We provide continuous educational content and specialized guidance to help you build and advance your professional career.</span>
        </p>
      </div>

    </div>
  </div>
</div>

<!-- SOCIAL -->
<div class="social-wrap">
  <div class="fade-in">
    <span class="section-label">
      <span class="ar">تابعنا:</span>
      <span class="en-text">Follow Us:</span>
    </span>
    <div class="divider"></div>
    <h2 class="section-title">
      <span class="ar">نحن على منصاتك المفضلة</span>
      <span class="en-text">We're on your favourite platforms</span>
    </h2>
    <p class="section-body" style="margin-bottom: 0;">
      <span class="ar">تابع سيرتي وابقَ على اطلاع بأحدث فرص العمل والنصائح المهنية والمحتوى التعليمي.</span>
      <span class="en-text">Follow Siratie and stay up to date with the latest job opportunities, career tips, and educational content.</span>
    </p>
  </div>
  <div class="social-grid fade-in" style="transition-delay:0.2s">

    <!-- TikTok -->
    <a href="https://www.tiktok.com/@sirati.sa" class="social-card" target="_blank" rel="noopener noreferrer">
      <svg viewBox="0 0 24 24" fill="currentColor"><path d="M19.59 6.69a4.83 4.83 0 01-3.77-4.25V2h-3.45v13.67a2.89 2.89 0 01-2.88 2.5 2.89 2.89 0 01-2.89-2.89 2.89 2.89 0 012.89-2.89c.28 0 .54.04.79.1V9.01a6.33 6.33 0 00-.79-.05 6.34 6.34 0 00-6.34 6.34 6.34 6.34 0 006.34 6.34 6.34 6.34 0 006.33-6.34V8.91a8.16 8.16 0 004.77 1.52V7a4.85 4.85 0 01-1-.31z"/></svg>
      TikTok
    </a>

    <!-- Instagram -->
    <a href="https://www.instagram.com/sirati.sa" class="social-card" target="_blank" rel="noopener noreferrer">
      <svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2.163c3.204 0 3.584.012 4.85.07 3.252.148 4.771 1.691 4.919 4.919.058 1.265.069 1.645.069 4.849 0 3.205-.012 3.584-.069 4.849-.149 3.225-1.664 4.771-4.919 4.919-1.266.058-1.644.07-4.85.07-3.204 0-3.584-.012-4.849-.07-3.26-.149-4.771-1.699-4.919-4.92-.058-1.265-.07-1.644-.07-4.849 0-3.204.013-3.583.07-4.849.149-3.227 1.664-4.771 4.919-4.919 1.266-.057 1.645-.069 4.849-.069zm0-2.163c-3.259 0-3.667.014-4.947.072-4.358.2-6.78 2.618-6.98 6.98-.059 1.281-.073 1.689-.073 4.948 0 3.259.014 3.668.072 4.948.2 4.358 2.618 6.78 6.98 6.98 1.281.058 1.689.072 4.948.072 3.259 0 3.668-.014 4.948-.072 4.354-.2 6.782-2.618 6.979-6.98.059-1.28.073-1.689.073-4.948 0-3.259-.014-3.667-.072-4.947-.196-4.354-2.617-6.78-6.979-6.98-1.281-.059-1.69-.073-4.949-.073zm0 5.838c-3.403 0-6.162 2.759-6.162 6.162s2.759 6.163 6.162 6.163 6.162-2.759 6.162-6.163c0-3.403-2.759-6.162-6.162-6.162zm0 10.162c-2.209 0-4-1.79-4-4 0-2.209 1.791-4 4-4s4 1.791 4 4c0 2.21-1.791 4-4 4zm6.406-11.845c-.796 0-1.441.645-1.441 1.44s.645 1.44 1.441 1.44c.795 0 1.439-.645 1.439-1.44s-.644-1.44-1.439-1.44z"/></svg>
      Instagram
    </a>

    <!-- LinkedIn -->
    <a href="https://www.linkedin.com/company/sirati.sa/" class="social-card" target="_blank" rel="noopener noreferrer">
      <svg viewBox="0 0 24 24" fill="currentColor"><path d="M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286zM5.337 7.433c-1.144 0-2.063-.926-2.063-2.065 0-1.138.92-2.063 2.063-2.063 1.14 0 2.064.925 2.064 2.063 0 1.139-.925 2.065-2.064 2.065zm1.782 13.019H3.555V9h3.564v11.452zM22.225 0H1.771C.792 0 0 .774 0 1.729v20.542C0 23.227.792 24 1.771 24h20.451C23.2 24 24 23.227 24 22.271V1.729C24 .774 23.2 0 22.222 0h.003z"/></svg>
      LinkedIn
    </a>

    <!-- Email -->
    <a href="mailto:info@siratie.com" class="social-card">
      <svg viewBox="0 0 24 24" fill="currentColor">
  <path d="M24 5.457v13.909c0 .904-.732 1.636-1.636 1.636h-3.819V11.73L12 16.64l-6.545-4.91v9.273H1.636A1.636 1.636 0 0 1 0 19.366V5.457c0-2.023 2.309-3.178 3.927-1.964L5.455 4.64 12 9.548l6.545-4.91 1.528-1.145C21.69 2.28 24 3.434 24 5.457z"/>
</svg>
      <span class="ar">تواصل معنا عبر البريد الإلكتروني</span>
      <span class="en-text">Contact us via email</span>
    </a>

  </div>
</div>

<!-- DOWNLOAD CTA -->
<div class="download-wrap">
  <div class="download-inner fade-in">
    <h2>
      <span class="ar">حمّل التطبيق الآن</span>
      <span class="en-text">Download the App Now</span>
    </h2>
    <p>
      <span class="ar">جميع الخدمات متاحة داخل التطبيق. ابدأ مسيرتك المهنية بالطريقة الصحيحة اليوم.</span>
      <span class="en-text">All services are available inside the app. Start your professional journey the right way, today.</span>
    </p>
    <div class="download-btns">
      <a href="{{ config('services.mobile_links.ios_app_store_url') }}" class="btn-dl ios" target="_blank" rel="noopener noreferrer">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M18.71 19.5c-.83 1.24-1.71 2.45-3.05 2.47-1.34.03-1.77-.79-3.29-.79-1.53 0-2 .77-3.27.82-1.31.05-2.3-1.32-3.14-2.53C4.25 17 2.94 12.45 4.7 9.39c.87-1.52 2.43-2.48 4.12-2.51 1.28-.02 2.5.87 3.29.87.78 0 2.26-1.07 3.8-.91.65.03 2.47.26 3.64 1.98-.09.06-2.17 1.28-2.15 3.81.03 3.02 2.65 4.03 2.68 4.04-.03.07-.42 1.44-1.38 2.83M13 3.5c.73-.83 1.94-1.46 2.94-1.5.13 1.17-.34 2.35-1.04 3.19-.69.85-1.83 1.51-2.95 1.42-.15-1.15.41-2.35 1.05-3.11z"/></svg>
        <div>
          <div style="font-size:0.72rem;opacity:0.75;font-weight:400">Download on the</div>
          <div>App Store</div>
        </div>
      </a>
      <a href="{{ config('services.mobile_links.android_play_url') }}" class="btn-dl android" target="_blank" rel="noopener noreferrer">
        <svg viewBox="0 0 24 24" fill="currentColor"><path d="M3.18 23.76c.3.17.66.2.99.06l12.46-7.2-2.63-2.63-10.82 9.77zm-1.12-20.9C2.03 3.1 2 3.34 2 3.58v16.84c0 .24.03.48.06.7l10.9-10.9-10.9-10.36zM20.43 10.5l-2.78-1.61-2.98 2.98 2.98 2.98 2.8-1.62c.8-.46.8-1.67-.02-2.13zM4.17.24C3.84.1 3.48.13 3.18.3L14.02 10.3 16.65 7.7 4.17.24z"/></svg>
        <div>
          <div style="font-size:0.72rem;opacity:0.75;font-weight:400">Get it on</div>
          <div>Google Play</div>
        </div>
      </a>
    </div>
  </div>
</div>

<!-- FOOTER -->
<footer style="padding: 30px 20px; text-align: center; border-top: 1px solid var(--border-soft); line-height: 1.8;">
  <p style="margin: 0; font-size: 0.95rem; font-weight: 500;">
    <span class="ar">سيرتي مملوك ومُشغَّل من قِبل <strong>Digital Pass Establishment</strong> — سجل تجاري رقم: <strong>7051100811</strong></span>
  </p>
  <p style="margin: 4px 0 0; font-size: 0.875rem; color: var(--text-muted);" dir="ltr">
    Siratie is owned and operated by <strong>Digital Pass Establishment</strong> (CR: 7051100811)
  </p>
  <p style="margin: 6px 0 0; font-size: 0.8125rem; color: var(--text-muted);">
    4392 Sheikh Mohammed Bin Othaimeen St, Taibah District, Dammam 32273, Additional No. 7676, Saudi Arabia | Phone: <a href="tel:+966591890300" style="color: var(--teal); text-decoration: none;">+966 59 189 0300</a> | Email: <a href="mailto:info@siratie.com" style="color: var(--teal); font-weight: 600;">info@siratie.com</a>
  </p>
  <div style="display: flex; justify-content: center; gap: 15px; margin-top: 12px; font-size: 0.875rem; flex-wrap: wrap;">
    <a href="/about/" style="color: var(--teal); text-decoration: none;">من نحن</a>
    <span>·</span>
    <a href="/contact/" style="color: var(--teal); text-decoration: none;">تواصل معنا</a>
    <span>·</span>
    <a href="/privacy/" style="color: var(--teal); text-decoration: none;">الخصوصية</a>
    <span>·</span>
    <a href="/terms/" style="color: var(--teal); text-decoration: none;">الشروط</a>
    <span>·</span>
    <a href="/en/" style="color: var(--teal); text-decoration: none;">English</a>
  </div>
  <p style="margin: 12px 0 0; font-size: 0.8125rem; color: var(--text-muted);">
    © 2026 سيرتي Siratie. جميع الحقوق محفوظة.
  </p>
</footer>

<script>
  // ── Theme toggle (dark default) ──
  function applyTheme(theme) {
    document.body.classList.toggle('light', theme === 'light');
  }
  function toggleTheme() {
    const isLight = document.body.classList.toggle('light');
    try { localStorage.setItem('sirati-theme', isLight ? 'light' : 'dark'); } catch (e) {}
  }
  (function initTheme() {
    let saved = null;
    try { saved = localStorage.getItem('sirati-theme'); } catch (e) {}
    applyTheme(saved === 'light' ? 'light' : 'dark');
  })();
  document.getElementById('themeBtn')?.addEventListener('click', toggleTheme);

  // ── Language toggle ──
  const langBtn = document.getElementById('langBtn');
  let isEn = false;
  function applyLang(en) {
    isEn = Boolean(en);
    document.body.classList.toggle('en', isEn);
    document.documentElement.setAttribute('lang', isEn ? 'en' : 'ar');
    document.documentElement.setAttribute('dir', isEn ? 'ltr' : 'rtl');
    document.title = isEn ? 'Siratie | Career Development Platform' : 'سيرتي | Siratie';
    if (langBtn) {
      langBtn.textContent = isEn ? 'ع' : 'EN';
      langBtn.setAttribute('aria-label', isEn ? 'التبديل إلى اللغة العربية' : 'Switch language to English');
    }
  }
  function toggleLang() {
    applyLang(!isEn);
    try { localStorage.setItem('sirati-lang', isEn ? 'en' : 'ar'); } catch (e) {}
  }
  (function initLang() {
    let saved = null;
    try { saved = localStorage.getItem('sirati-lang'); } catch (e) {}
    if (saved === 'en') applyLang(true);
  })();
  langBtn?.addEventListener('click', toggleLang);

  // ── Scroll fade-in ──
  const observer = new IntersectionObserver((entries) => {
    entries.forEach(e => {
      if (e.isIntersecting) {
        e.target.classList.add('visible');
        observer.unobserve(e.target);
      }
    });
  }, { threshold: 0.15 });

  document.querySelectorAll('.fade-in').forEach(el => observer.observe(el));
</script>
<script>
  (function trackVisit() {
    function send() {
      try {
        const body = JSON.stringify({ path: location.pathname, locale: document.documentElement.lang || 'ar', referrer: document.referrer || '' });
        const sent = navigator.sendBeacon && navigator.sendBeacon('/api/site-visits', new Blob([body], { type: 'application/json' }));
        if (!sent) {
          fetch('/api/site-visits', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true }).catch(() => {});
        }
      } catch (e) {}
    }
    if (document.prerendering) {
      document.addEventListener('prerenderingchange', send, { once: true });
    } else {
      send();
    }
  })();
</script>
</body>
</html>