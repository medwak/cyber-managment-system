document.addEventListener('click', e => {
  const b = e.target.closest('button');
  if (!b) return;
  if (b.dataset.confirm && !confirm(b.dataset.confirm)) e.preventDefault();
  if ('print' in b.dataset) window.print();
});
// Refresh the floor view without reloading the page.
if (document.getElementById('live')) {
  setInterval(async () => {
    try {
      const html = await (await fetch(location.href, { cache: 'no-store' })).text();
      const next = new DOMParser().parseFromString(html, 'text/html').getElementById('live');
      if (next) document.getElementById('live').replaceWith(next);
      else location.reload();
    } catch (e) { /* server briefly unreachable */ }
  }, 5000);
}
