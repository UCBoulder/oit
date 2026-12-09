(function ($, Drupal, once) {
  Drupal.behaviors.oitNodePageForm = {
    attach: function (context) {
      once('oit-copy', '.oit-copy', context).forEach(function (el) {
        $(el).on('click', function () {
          Drupal.oit.copySnippet($(this).attr('data-clipboard'));
        });
      });
    },
  };
}(jQuery, Drupal, once));
