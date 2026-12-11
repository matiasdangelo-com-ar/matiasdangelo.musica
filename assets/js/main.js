/* ==========================================================================
   Matías Dangelo — Sitio Oficial
   JavaScript Vanilla (0 dependencias)
   - Navegación móvil + scroll header
   - Reproductores YouTube con referrerpolicy (evita Error 153) y fallback en file://
   - Galería con visor Lightbox accesible + lectura de data/content.json en HTTP
   ========================================================================== */

(() => {
  'use strict';

  const isFileProtocol = window.location.protocol === 'file:';
  const header = document.getElementById('siteHeader');
  const menuToggle = document.getElementById('menuToggle');
  const mobileNav = document.getElementById('mobileNav');
  const yearEl = document.getElementById('currentYear');

  if (yearEl) {
    yearEl.textContent = String(Math.max(2027, new Date().getFullYear()));
  }

  /* 1. Header scroll state & floating next-section chevron */
  const scrollNextBtn = document.getElementById('scrollNext');
  const heroSection = document.getElementById('inicio');
  const heroTitle = document.querySelector('.hero__title');
  const navSections = Array.from(document.querySelectorAll('main > section[id]'));

  const getNextSection = () => {
    const threshold = window.scrollY + (header ? header.offsetHeight : 76) + 20;
    return navSections.find((sec) => sec.offsetTop > threshold) || null;
  };

  const onScroll = () => {
    const headerH = header ? header.offsetHeight : 76;
    const pastHeroTitle = heroTitle
      ? heroTitle.getBoundingClientRect().bottom < headerH + 8
      : window.scrollY > 260;

    if (header) {
      header.classList.toggle('is-scrolled', window.scrollY > 24);
      header.classList.toggle('is-past-hero', pastHeroTitle);
    }

    if (scrollNextBtn && heroSection) {
      const heroBottom = heroSection.offsetTop + heroSection.offsetHeight;
      const pastHero = window.scrollY > heroBottom * 0.45;
      const remaining = document.documentElement.scrollHeight - (window.scrollY + window.innerHeight);
      const nextSec = getNextSection();
      const shouldShow = pastHero && remaining > 120 && Boolean(nextSec);

      scrollNextBtn.classList.toggle('is-visible', shouldShow);
      scrollNextBtn.setAttribute('aria-hidden', String(!shouldShow));
      scrollNextBtn.tabIndex = shouldShow ? 0 : -1;

      if (nextSec) {
        const heading = nextSec.querySelector('h2')?.textContent?.trim();
        if (heading) {
          scrollNextBtn.setAttribute('aria-label', `Bajar a ${heading}`);
        }
      }
    }
  };

  if (scrollNextBtn) {
    scrollNextBtn.addEventListener('click', () => {
      const nextSec = getNextSection();
      if (nextSec) {
        nextSec.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    });
  }

  window.addEventListener('scroll', onScroll, { passive: true });
  window.addEventListener('resize', onScroll, { passive: true });
  onScroll();

  /* 2. Mobile drawer */
  const setMenuOpen = (open) => {
    if (!menuToggle || !mobileNav) return;
    menuToggle.setAttribute('aria-expanded', String(open));
    mobileNav.classList.toggle('is-open', open);
    mobileNav.setAttribute('aria-hidden', String(!open));
    document.body.style.overflow = open ? 'hidden' : '';
  };

  if (menuToggle && mobileNav) {
    menuToggle.addEventListener('click', () => {
      const isOpen = menuToggle.getAttribute('aria-expanded') === 'true';
      setMenuOpen(!isOpen);
    });

    mobileNav.querySelectorAll('a').forEach((link) => {
      link.addEventListener('click', () => setMenuOpen(false));
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && mobileNav.classList.contains('is-open')) {
        setMenuOpen(false);
      }
    });

    window.addEventListener('resize', () => {
      if (window.innerWidth > 768 && mobileNav.classList.contains('is-open')) {
        setMenuOpen(false);
      }
    });
  }

  /* 3. Scroll reveal */
  const revealEls = document.querySelectorAll('.reveal');
  if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(
      (entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) {
            entry.target.classList.add('is-visible');
            observer.unobserve(entry.target);
          }
        });
      },
      { threshold: 0.12, rootMargin: '0px 0px -40px 0px' }
    );
    revealEls.forEach((el) => observer.observe(el));
  } else {
    revealEls.forEach((el) => el.classList.add('is-visible'));
  }

  /* 4. Playlist YouTube embed (evita Error 153 si se abre como archivo local file://) */
  const playlistEmbedWrap = document.getElementById('ytPlaylistWrap');
  if (playlistEmbedWrap) {
    const playlistId = playlistEmbedWrap.dataset.playlistId;
    const playlistUrl = playlistEmbedWrap.dataset.playlistUrl;
    if (isFileProtocol && playlistUrl) {
      playlistEmbedWrap.innerHTML = `
        <div class="embed-local-fallback">
          <p>YouTube bloquea reproductores incrustados cuando la página se abre como archivo local (<code>file://</code>). Al subirla a Hostinger (o verla por servidor local <code>http://</code>) el reproductor se muestra automáticamente.</p>
          <a class="btn btn--primary btn--sm" href="${playlistUrl}" target="_blank" rel="noopener noreferrer">Escuchar en YouTube</a>
        </div>`;
    } else if (playlistId) {
      const iframe = document.createElement('iframe');
      iframe.src = `https://www.youtube.com/embed/videoseries?list=${encodeURIComponent(playlistId)}`;
      iframe.title = 'Playlist oficial Una parte de mí — Matías Dangelo';
      iframe.referrerPolicy = 'strict-origin-when-cross-origin';
      iframe.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
      iframe.allowFullscreen = true;
      iframe.loading = 'lazy';
      playlistEmbedWrap.innerHTML = '';
      playlistEmbedWrap.appendChild(iframe);
    }
  }

  /* 5. YouTube Videoclip Facade (evita Error 153 con referrerpolicy + fallback en file://) */
  const ytFacade = document.getElementById('ytFacade');
  if (ytFacade) {
    const activateVideo = () => {
      const videoId = ytFacade.dataset.videoId;
      const videoUrl = ytFacade.dataset.videoUrl;
      if (!videoId || ytFacade.dataset.loaded === 'true') return;

      // En file:// los navegadores no envían Referer y YouTube devuelve Error 153:
      // abrimos el video directo en YouTube en una pestaña nueva.
      if (isFileProtocol && videoUrl) {
        window.open(videoUrl, '_blank', 'noopener,noreferrer');
        return;
      }

      ytFacade.dataset.loaded = 'true';
      const videoStage = document.getElementById('videoStage');
      if (videoStage) videoStage.classList.add('is-playing');
      const iframe = document.createElement('iframe');
      iframe.src = `https://www.youtube.com/embed/${encodeURIComponent(videoId)}?autoplay=1&rel=0`;
      iframe.title = ytFacade.dataset.videoTitle || 'Video oficial en YouTube';
      iframe.referrerPolicy = 'strict-origin-when-cross-origin';
      iframe.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
      iframe.allowFullscreen = true;
      ytFacade.innerHTML = '';
      ytFacade.appendChild(iframe);
    };

    ytFacade.addEventListener('click', activateVideo);
    ytFacade.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') {
        e.preventDefault();
        activateVideo();
      }
    });
  }

  /* 6. Gallery Lightbox */
  const galleryGrid = document.getElementById('galleryGrid');
  const lightbox = document.getElementById('lightbox');
  const lbImg = document.getElementById('lightboxImg');
  const lbCaption = document.getElementById('lightboxCaption');
  const lbClose = document.getElementById('lightboxClose');
  const lbPrev = document.getElementById('lightboxPrev');
  const lbNext = document.getElementById('lightboxNext');

  let cards = [];
  let currentIndex = 0;

  const openLightbox = (index) => {
    if (!lightbox || !lbImg || !cards.length) return;
    currentIndex = (index + cards.length) % cards.length;
    const card = cards[currentIndex];
    const img = card.querySelector('img');
    lbImg.src = img.src;
    lbImg.alt = img.alt;
    if (lbCaption) lbCaption.textContent = card.dataset.caption || img.alt;
    lightbox.classList.add('is-open');
    lightbox.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    if (lbClose) lbClose.focus();
  };

  const closeLightbox = () => {
    if (!lightbox) return;
    lightbox.classList.remove('is-open');
    lightbox.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
  };

  const bindGalleryEvents = () => {
    cards = Array.from(galleryGrid ? galleryGrid.querySelectorAll('.gallery-card') : []);
    cards.forEach((card, idx) => {
      card.addEventListener('click', () => openLightbox(idx));
      card.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          openLightbox(idx);
        }
      });
    });
  };

  if (lbClose) lbClose.addEventListener('click', closeLightbox);
  if (lbPrev) lbPrev.addEventListener('click', () => openLightbox(currentIndex - 1));
  if (lbNext) lbNext.addEventListener('click', () => openLightbox(currentIndex + 1));

  if (lightbox) {
    lightbox.addEventListener('click', (e) => {
      if (e.target === lightbox) closeLightbox();
    });
    document.addEventListener('keydown', (e) => {
      if (!lightbox.classList.contains('is-open')) return;
      if (e.key === 'Escape') closeLightbox();
      if (e.key === 'ArrowLeft') openLightbox(currentIndex - 1);
      if (e.key === 'ArrowRight') openLightbox(currentIndex + 1);
    });

    // Deslizar con el dedo en celulares (swipe izquierda/derecha)
    let touchStartX = 0;
    lightbox.addEventListener(
      'touchstart',
      (e) => {
        touchStartX = e.changedTouches[0].clientX;
      },
      { passive: true }
    );
    lightbox.addEventListener(
      'touchend',
      (e) => {
        const deltaX = e.changedTouches[0].clientX - touchStartX;
        if (Math.abs(deltaX) > 45) {
          openLightbox(deltaX > 0 ? currentIndex - 1 : currentIndex + 1);
        }
      },
      { passive: true }
    );
  }

  /* 7. Hidratación desde data/content.json en HTTP/Hostinger */
  const escapeHtml = (str) =>
    String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');

  const hydrateFromJson = async () => {
    if (isFileProtocol) {
      bindGalleryEvents();
      return;
    }
    try {
      const res = await fetch('data/content.json', { cache: 'no-cache' });
      if (!res.ok) throw new Error('JSON unavailable');
      const data = await res.json();

      const bioContainer = document.getElementById('bioParagraphs');
      if (bioContainer && Array.isArray(data.bio?.paragraphs)) {
        bioContainer.innerHTML = data.bio.paragraphs.map((p) => `<p>${escapeHtml(p)}</p>`).join('');
      }

      const factsContainer = document.getElementById('bioFacts');
      if (factsContainer && Array.isArray(data.bio?.facts)) {
        factsContainer.innerHTML = data.bio.facts
          .map(
            (f) => `
            <div class="fact-card">
              <div class="fact-card__label">${escapeHtml(f.label)}</div>
              <div class="fact-card__value">${escapeHtml(f.value)}</div>
            </div>`
          )
          .join('');
      }

      if (galleryGrid && Array.isArray(data.gallery) && data.gallery.length > 0) {
        galleryGrid.innerHTML = data.gallery
          .map(
            (item) => `
            <figure class="gallery-card" tabindex="0" role="button" data-caption="${escapeHtml(item.caption)}" aria-label="Ampliar foto: ${escapeHtml(item.alt)}">
              <img src="${escapeHtml(item.src)}" alt="${escapeHtml(item.alt)}" loading="lazy" decoding="async" />
            </figure>`
          )
          .join('');
      }
    } catch (_) {
      // Mantiene el HTML estático si falla la lectura
    } finally {
      bindGalleryEvents();
    }
  };

  hydrateFromJson();

  /* 8. Registro silencioso y sin cookies de visita en Hostinger (invisible para el usuario) */
  const host = window.location.hostname;
  const isLocalHost = isFileProtocol || host === 'localhost' || host === '127.0.0.1';
  if (!isLocalHost) {
    try {
      if (!sessionStorage.getItem('md_hit')) {
        sessionStorage.setItem('md_hit', '1');
        if (navigator.sendBeacon) {
          navigator.sendBeacon('api/v.php');
        } else {
          fetch('api/v.php', { method: 'POST', keepalive: true }).catch(() => {});
        }
      }
    } catch (_) {
      // Silencioso si el navegador bloquea storage o red
    }
  }
})();
