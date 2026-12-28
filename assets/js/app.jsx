import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../css/palettes.css';
import '../css/fonts.css';
import '../css/app.css';
import '../css/public.css';
import '../css/dashboard.css';

function Details({ label, detail }) {
  const [expanded, setExpanded] = useState(false);
  return (
    <>
      <button type="button" aria-expanded={expanded} onClick={() => setExpanded(!expanded)}>
        {label} <span aria-hidden="true">{expanded ? '−' : '+'}</span>
      </button>
      {expanded && <p>{detail}</p>}
    </>
  );
}

document.querySelectorAll('[data-details]').forEach((element) => {
  createRoot(element).render(<Details label={element.dataset.label} detail={element.dataset.detail} />);
});

// Progressive enhancement: live preview color and font palettes on the owner appearance form.
const dashMenuButton = document.querySelector('[data-dash-menu]');
const dashOverlay = document.querySelector('[data-dash-overlay]');
const setDashSidebarOpen = (open) => {
  document.body.classList.toggle('dash-sidebar-open', open);
  if (dashMenuButton) dashMenuButton.setAttribute('aria-expanded', open ? 'true' : 'false');
  if (dashOverlay) dashOverlay.hidden = !open;
};
if (dashMenuButton) {
  dashMenuButton.addEventListener('click', () => {
    setDashSidebarOpen(!document.body.classList.contains('dash-sidebar-open'));
  });
}
if (dashOverlay) {
  dashOverlay.addEventListener('click', () => setDashSidebarOpen(false));
}

const LANG_STORAGE_KEY = 'fonitas.lang';
const persistLanguage = (nextLang) => {
  if (nextLang !== 'en' && nextLang !== 'de') return;
  try { localStorage.setItem(LANG_STORAGE_KEY, nextLang); } catch { /* ignore quota / private mode */ }
  document.cookie = `fonitas_lang=${nextLang}; Path=/; Max-Age=31536000; SameSite=Lax`;
};

document.querySelectorAll('[data-lang-switch]').forEach((link) => {
  const nextLang = link.getAttribute('data-lang-switch');
  if (!nextLang) return;
  link.setAttribute('href', window.location.pathname.replace(/^\/(en|de)(?=\/|$)/, `/${nextLang}`) + window.location.search);
  link.addEventListener('click', () => persistLanguage(nextLang));
});

const currentLang = document.documentElement.lang === 'de' ? 'de' : 'en';
persistLanguage(currentLang);

const profileRoot = document.querySelector('[data-profile]');
const profileButton = document.querySelector('[data-profile-open]');
const profileMenu = document.querySelector('[data-profile-menu]');
if (profileRoot && profileButton && profileMenu) {
  const setProfileOpen = (open) => {
    profileMenu.hidden = !open;
    profileButton.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  profileButton.addEventListener('click', (event) => {
    event.stopPropagation();
    setProfileOpen(profileMenu.hidden);
  });
  document.addEventListener('click', (event) => {
    if (!profileRoot.contains(event.target)) setProfileOpen(false);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setProfileOpen(false);
  });
}

const langOpenButton = document.querySelector('[data-lang-open]');
const langModal = document.querySelector('[data-lang-modal]');
if (langOpenButton && langModal instanceof HTMLDialogElement) {
  const setLangModalOpen = (open) => {
    langOpenButton.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && !langModal.open) langModal.showModal();
    if (!open && langModal.open) langModal.close();
  };
  langOpenButton.addEventListener('click', () => setLangModalOpen(true));
  langModal.addEventListener('close', () => langOpenButton.setAttribute('aria-expanded', 'false'));
  langModal.addEventListener('click', (event) => {
    if (event.target === langModal) setLangModalOpen(false);
  });
}

const otpForm = document.querySelector('[data-otp-form]');
if (otpForm) {
  const fallback = otpForm.querySelector('.otp-fallback');
  const boxesWrap = otpForm.querySelector('[data-otp-boxes]');
  const digits = [...otpForm.querySelectorAll('.otp-digit')];
  if (fallback instanceof HTMLInputElement && boxesWrap && digits.length === 6) {
    const syncCode = () => {
      fallback.value = digits.map((digit) => digit.value).join('');
    };
    const fillFrom = (raw, startIndex = 0) => {
      const numbers = raw.replace(/\D/g, '').slice(0, 6 - startIndex).split('');
      numbers.forEach((number, offset) => {
        digits[startIndex + offset].value = number;
      });
      const nextIndex = Math.min(startIndex + numbers.length, 5);
      digits[nextIndex].focus();
      syncCode();
    };
    boxesWrap.hidden = false;
    otpForm.setAttribute('data-otp-ready', '');
    fallback.tabIndex = -1;
    fallback.required = false;
    digits[0].focus();
    digits.forEach((digit, index) => {
      digit.addEventListener('input', () => {
        const cleaned = digit.value.replace(/\D/g, '');
        if (cleaned.length > 1) {
          fillFrom(cleaned, index);
          return;
        }
        digit.value = cleaned.slice(-1);
        syncCode();
        if (digit.value && index < 5) digits[index + 1].focus();
      });
      digit.addEventListener('keydown', (event) => {
        if (event.key === 'Backspace' && !digit.value && index > 0) {
          digits[index - 1].focus();
          digits[index - 1].value = '';
          syncCode();
        }
        if (event.key === 'ArrowLeft' && index > 0) digits[index - 1].focus();
        if (event.key === 'ArrowRight' && index < 5) digits[index + 1].focus();
      });
      digit.addEventListener('paste', (event) => {
        event.preventDefault();
        fillFrom(event.clipboardData?.getData('text') ?? '', index);
      });
    });
    otpForm.addEventListener('submit', (event) => {
      syncCode();
      if (!/^[0-9]{6}$/.test(fallback.value)) {
        event.preventDefault();
        digits.find((digit) => !digit.value)?.focus();
      }
    });
  }
}

const siteMenuButton = document.querySelector('[data-site-menu]');
const siteHeader = document.querySelector('[data-site-header]');
if (siteMenuButton && siteHeader) {
  const setSiteMenuOpen = (open) => {
    siteHeader.classList.toggle('is-open', open);
    siteMenuButton.setAttribute('aria-expanded', open ? 'true' : 'false');
    siteMenuButton.textContent = open
      ? (siteMenuButton.dataset.labelClose || 'Close')
      : (siteMenuButton.dataset.labelOpen || 'Menu');
  };
  siteMenuButton.addEventListener('click', () => {
    setSiteMenuOpen(!siteHeader.classList.contains('is-open'));
  });
  siteHeader.querySelectorAll('a').forEach((link) => {
    link.addEventListener('click', () => setSiteMenuOpen(false));
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') setSiteMenuOpen(false);
  });
}

const appearanceForm = document.querySelector('[data-appearance-form]');
if (appearanceForm) {
  appearanceForm.addEventListener('change', (event) => {
    const target = event.target;
    if (!(target instanceof HTMLInputElement)) return;
    if (target.name === 'color_palette') {
      document.documentElement.dataset.palette = target.value;
    } else if (target.name === 'font_palette') {
      document.documentElement.dataset.font = target.value;
    }
  });
}
