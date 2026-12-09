/**
 * @file
 * Choices.js for hierarchical selects, with per-level styling.
 *
 * Drupal labels hierarchical options with dash prefixes: menus use "-- " per
 * level (MenuParentFormSelector), taxonomy uses "-" per level (TermSelection).
 * Before Choices reads the options, the prefix is stripped and turned into an
 * oit-tree-depth-N class (via Choices' data-label-class support), which
 * css/oit_choices_tree.css uses to indent and style each level.
 *
 * Select attributes, set by FormHooks::attachChoicesTree():
 * - data-tree-step: dashes per level (2 for menus, 1 for taxonomy).
 * - data-tree-offset: added to the depth, so top-level items land on depth 1.
 * - data-options: JSON merged into the Choices options.
 */

(function ($, Drupal, once) {
  /**
   * Initializes Choices on select.oit-choices-tree elements.
   *
   * @type {Drupal~behavior}
   */
  Drupal.behaviors.oitChoicesTree = {
    attach: function (context) {
      if (!window.Choices) {
        return;
      }
      once('oit-choices-tree', 'select.oit-choices-tree', context).forEach(function (select) {
        var step = parseInt(select.getAttribute('data-tree-step'), 10) || 1;
        var offset = parseInt(select.getAttribute('data-tree-offset'), 10) || 0;

        Array.prototype.forEach.call(select.options, function (option) {
          var match = option.text.match(/^(-+) ?(.*)$/);
          var depth = offset;
          if (match) {
            depth += Math.floor(match[1].length / step);
            // Plain text only: textContent never parses HTML.
            option.textContent = match[2];
          }
          // Anything past 9 shares the last style.
          option.setAttribute('data-label-class', 'oit-tree-depth-' + Math.min(depth, 9));
        });

        // Same defaults and strings as webform's Choices behavior.
        var options = {
          shouldSort: false,
          loadingText: Drupal.t('Loading...'),
          noResultsText: Drupal.t('No results found'),
          noChoicesText: Drupal.t('No choices to choose from'),
          itemSelectText: Drupal.t('Press to select'),
        };
        if (select.multiple) {
          options.removeItemButton = true;
        }
        if (select.hasAttribute('data-options')) {
          options = $.extend(true, options, JSON.parse(select.getAttribute('data-options')));
        }

        // Stored the same way webform stores its Choices instances.
        $(select).data('choices', new Choices(select, options));
      });
    },
  };
}(jQuery, Drupal, once));
