/**
 * @file
 * Client-side search and category filter for the software catalog.
 */

((Drupal, once) => {
  'use strict';

  // Category options. Entries with an empty value are group headers.
  const categories = [
    ['', 'Choose From Categories'],
    ['', '--- Affiliation ---'],
    ['faculty', 'Faculty'],
    ['Faculty/Staff', 'Faculty/Staff'],
    ['student', 'Students'],
    ['', '--- Campus ---'],
    ['boulder', 'Boulder'],
    ['colorado springs', 'Colorado Springs'],
    ['denver', 'Denver'],
    ['', '--- Operating System ---'],
    ['linux', 'Linux'],
    ['mac', 'Mac OS X'],
    ['windows', 'Windows'],
    ['', '--- License Type ---'],
    ['no fee', 'no fee'],
    ['online purchase', 'online purchase, CU Book Store or Marketplace'],
    ['special rates', 'special rates'],
  ];

  /**
   * Splits a query into terms; double-quoted phrases stay together.
   *
   * @param {string} query
   *   The raw search text.
   *
   * @return {string[]}
   *   Lowercased search terms.
   */
  const parseTerms = (query) => {
    let rest = query.toLowerCase();
    const terms = [];
    rest = rest.replace(/"([^"]*)"/g, (match, phrase) => {
      if (phrase.trim() !== '') {
        terms.push(phrase);
      }
      return ' ';
    });
    return terms.concat(rest.split(/\s+/).filter(Boolean));
  };

  Drupal.behaviors.oitDownloadsSearch = {
    attach(context) {
      once('oit-downloads-search', '#apps', context).forEach((wrapper) => {
        const list = wrapper.querySelector('ul.list');
        if (!list) {
          return;
        }
        list.querySelectorAll('dl').forEach((dl) => dl.classList.add('downloads'));

        let input = wrapper.querySelector('input.search');
        if (!input) {
          input = document.createElement('input');
          input.className = 'search';
          input.name = 's';
          input.type = 'search';
          input.placeholder = 'search';
          input.setAttribute('aria-label', Drupal.t('Search software'));

          const select = document.createElement('select');
          select.className = 'search-category';
          select.setAttribute('aria-label', Drupal.t('Filter software by category'));
          categories.forEach(([value, label]) => {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = label;
            select.append(option);
          });

          list.before(input, ' ', select);

          select.addEventListener('change', () => {
            input.value = select.value;
            filter();
          });
        }

        const items = Array.from(list.children).filter((el) => el.tagName === 'LI');
        // Cache lowercased text per item, computed once.
        const texts = items.map((li) => li.textContent.toLowerCase());
        let lastQuery = '';
        let timer = null;

        function filter() {
          window.clearTimeout(timer);
          const query = input.value;
          const terms = parseTerms(query);
          let count = 0;
          items.forEach((li, i) => {
            const match = terms.every((term) => texts[i].includes(term));
            li.style.display = match ? '' : 'none';
            if (match) {
              count++;
            }
          });
          if (query !== lastQuery) {
            lastQuery = query;
            Drupal.announce(Drupal.formatPlural(count, '1 software item found', '@count software items found'));
          }
        }

        input.addEventListener('input', () => {
          window.clearTimeout(timer);
          timer = window.setTimeout(filter, 150);
        });
        // Apply any value the browser restored on page load, silently.
        if (input.value !== '') {
          lastQuery = input.value;
          filter();
        }
      });
    },
  };
})(Drupal, once);
