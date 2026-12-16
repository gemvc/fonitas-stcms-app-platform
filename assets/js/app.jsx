import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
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
