const contents = document.getElementById('contents');
const mobileLayout = window.matchMedia('(max-width: 50rem)');
const sectionLinks = contents.querySelectorAll('nav a');

contents.open = !mobileLayout.matches;
mobileLayout.addEventListener('change', () => {
  contents.open = !mobileLayout.matches;
});

for (const link of sectionLinks) {
  link.addEventListener('click', () => {
    if (mobileLayout.matches) contents.open = false;
  });
}

function updateCurrentSection() {
  const target = document.getElementById(location.hash.slice(1));
  const section = target?.closest('section');
  for (const link of sectionLinks) {
    if (section && link.hash === '#' + section.id) {
      link.setAttribute('aria-current', 'location');
    } else {
      link.removeAttribute('aria-current');
    }
  }
}

updateCurrentSection();
window.addEventListener('hashchange', updateCurrentSection);

const dialog = document.getElementById('search-dialog');
if (typeof dialog.showModal === 'function') {
  const searchButton = document.getElementById('open-search');
  const closeButton = document.getElementById('close-search');
  const query = document.getElementById('search-query');
  const status = document.getElementById('search-status');
  const results = document.getElementById('search-results');
  const entries = [];

  for (const section of document.querySelectorAll('main section')) {
    const category = section.querySelector('h2').textContent;
    let entry;
    for (const child of section.children) {
      if (child.matches('h2, h3')) {
        entry = {
          id: child.id || section.id,
          title: child.textContent,
          category,
          passages: [],
        };
        entries.push(entry);
      } else if (entry) {
        entry.passages.push(child.textContent.replace(/\s+/g, ' ').trim());
      }
    }
  }

  function openSearch() {
    if (!dialog.open) dialog.showModal();
    query.focus();
    query.select();
  }

  function showResults() {
    const terms = query.value.toLowerCase().match(/[\p{L}\p{N}]+/gu) ?? [];
    status.textContent = '';
    results.replaceChildren();
    if (terms.length === 0) return;

    const matches = [];
    for (const entry of entries) {
      const title = entry.title.toLowerCase();
      const body = [entry.category, ...entry.passages].join(' ').toLowerCase();
      if (!terms.every(term => title.includes(term) || body.includes(term))) continue;

      const titleMatches = terms.filter(term => title.includes(term)).length;
      matches.push({ entry, score: titleMatches + Number(title.includes(terms.join(' '))) });
    }
    matches.sort((a, b) => b.score - a.score);

    const shown = matches.slice(0, 10);
    if (matches.length === 0) {
      status.textContent = 'No matching sections.';
    } else if (matches.length > shown.length) {
      status.textContent = 'Showing ' + shown.length + ' of ' + matches.length + ' matching sections.';
    } else {
      status.textContent = matches.length + (matches.length === 1 ? ' matching section.' : ' matching sections.');
    }

    for (const { entry } of shown) {
      const item = document.createElement('li');
      const link = document.createElement('a');
      link.href = '#' + entry.id;
      link.textContent = entry.title;

      const passage = entry.passages.find(text => terms.some(term => text.toLowerCase().includes(term)));
      if (passage) {
        const lower = passage.toLowerCase();
        const at = Math.min(...terms.map(term => lower.indexOf(term)).filter(index => index >= 0));
        const start = Math.max(0, at - 32);
        const excerpt = passage.slice(start, start + 140);
        const description = document.createElement('span');
        description.textContent = (start ? '…' : '') + excerpt + (start + 140 < passage.length ? '…' : '');
        link.append(description);
      }

      item.append(link);
      results.append(item);
    }
  }

  searchButton.hidden = false;
  searchButton.addEventListener('click', openSearch);
  closeButton.addEventListener('click', () => dialog.close());
  query.addEventListener('input', showResults);
  query.addEventListener('keydown', event => {
    if (event.key === 'Enter' && !event.isComposing) results.querySelector('a')?.click();
  });
  results.addEventListener('click', event => {
    const link = event.target.closest('a');
    if (!link || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    dialog.close();
    const target = document.getElementById(link.hash.slice(1));
    target.tabIndex = -1;
    target.focus({ preventScroll: true });
  });
  window.addEventListener('keydown', event => {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      openSearch();
    }
  });
}
