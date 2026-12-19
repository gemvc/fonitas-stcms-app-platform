import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import '../css/palettes.css';
import '../css/fonts.css';
import '../css/app.css';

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
