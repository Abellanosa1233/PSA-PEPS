/* Documents drawn at paper size (Special Order, CS Form 212, leave form) on a phone or a narrow window: the whole
   width of the page is shown, scaled down, with a button for the full size, which scrolls sideways.
   Put data-fit-paper on the box around the pages; data-fit-paper="always" fits it on any screen too narrow for it
   (Request leave, where the form shares the page). Only the screen is scaled: printing isn't (so-pdf.js takes
   .is-fit off while it makes the PDF). */
(() => {
  const boxes = document.querySelectorAll('[data-fit-paper]');
  if (!boxes.length) return;

  const style = document.createElement('style');
  style.textContent = `
    [data-fit-paper] { min-width: 0; max-width: 100%; }
    .fit-paper-bar { display: flex; justify-content: flex-end; margin: 8px; }
    .fit-paper-bar[hidden] { display: none; }
    .fit-paper-bar button { min-height: 36px; padding: 0 14px; border: 1px solid #b9c5d4; border-radius: 8px; background: #fff; color: #1b2a3d; font: 600 12.5px "Segoe UI", Arial, sans-serif; cursor: pointer; }
    @media screen {
      [data-fit-paper].is-narrow { overflow-x: auto; justify-content: start; padding-inline: 0; }
      [data-fit-paper].is-narrow > * { margin-inline: 0; }
      [data-fit-paper].is-fit > * { zoom: var(--paper-fit); }
    }
    @media print { .fit-paper-bar { display: none; } }`;
  document.head.append(style);

  boxes.forEach((box) => {
    const bar = document.createElement('div');
    const button = document.createElement('button');
    let full = false;
    bar.className = 'fit-paper-bar';
    button.type = 'button';
    bar.append(button);
    box.before(bar);

    const fit = () => {
      box.classList.remove('is-fit', 'is-narrow');
      const paper = Math.max(...Array.from(box.children, (page) => page.offsetWidth));
      const narrow = (box.dataset.fitPaper === 'always' || window.matchMedia('(max-width: 900px)').matches) && paper > box.clientWidth;
      bar.hidden = !narrow;
      if (!narrow) return;
      box.classList.add('is-narrow');
      box.style.setProperty('--paper-fit', box.clientWidth / paper);
      box.classList.toggle('is-fit', !full);
      button.textContent = full ? 'Fit to screen' : 'View full size';
    };
    button.addEventListener('click', () => { full = !full; fit(); });

    let width = window.innerWidth;
    window.addEventListener('resize', () => {
      if (window.innerWidth === width) return; // a phone's address bar or keyboard changes only the height
      width = window.innerWidth;
      fit();
    });
    window.addEventListener('load', fit);
    fit();
  });
})();
