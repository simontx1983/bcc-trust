/* global wp */
/**
 * Media Library picker for a URL field in wp-admin.
 *
 * A button with the class `bcc-media-url-pick` names the URL input it fills
 * (`data-target`) and, optionally, an <img> preview (`data-preview`). The
 * button is rendered `hidden` and is shown here only when the core media
 * modal loaded, so without it the field stays a plain paste-a-link input.
 *
 * Choosing an image (uploaded from the computer or already in the library)
 * writes the attachment's URL into the input. Nothing else changes: the form
 * still posts that URL, and the server still sanitises it on save.
 *
 * Enqueued by ChainsPage::enqueue_assets(), after wp_enqueue_media().
 */
(function () {
    'use strict';

    if (!window.wp || !window.wp.media) {
        return;
    }

    function isHttpUrl(value) {
        return typeof value === 'string' && /^https?:\/\//i.test(value);
    }

    function showPreview(img, url) {
        if (!img) {
            return;
        }
        if (isHttpUrl(url)) {
            img.src = url;
            img.style.display = '';
        } else {
            img.removeAttribute('src');
            img.style.display = 'none';
        }
    }

    document.querySelectorAll('.bcc-media-url-pick').forEach(function (button) {
        var input   = document.getElementById(button.getAttribute('data-target') || '');
        var preview = document.getElementById(button.getAttribute('data-preview') || '');
        var frame   = null;

        if (!input) {
            return;
        }

        button.hidden = false;

        input.addEventListener('input', function () {
            showPreview(preview, input.value.trim());
        });

        button.addEventListener('click', function (event) {
            event.preventDefault();

            if (frame === null) {
                frame = wp.media({
                    title: button.getAttribute('data-title') || '',
                    button: { text: button.getAttribute('data-button') || '' },
                    library: { type: 'image' },
                    multiple: false
                });

                frame.on('select', function () {
                    var attachment = frame.state().get('selection').first();
                    var url        = attachment ? attachment.get('url') : '';

                    if (!isHttpUrl(url)) {
                        return;
                    }
                    input.value = url;
                    showPreview(preview, url);
                    input.focus();
                });
            }

            frame.open();
        });
    });
})();
