/* global clemEditorReview, wp */
(function () {
    'use strict';

    var config = window.clemEditorReview;
    if (!config) {
        return;
    }
    var reviewSequence = 0;

    function showWarning(names) {
        if (!names.length) {
            return;
        }
        var text = config.message + '\n\n' + names.slice(0, 10).join('\n');
        if (names.length > 10) {
            text += '\n\n' + config.more;
        }
        window.alert(text);
    }

    function panelChoices(panel) {
        if (!panel) {
            return '';
        }
        return JSON.stringify(Array.from(panel.querySelectorAll('select')).map(function (select) {
            return [select.name, select.value];
        }));
    }

    function checkSavedPost(sequence) {
        var panel = document.querySelector('#clem-overrides .inside');
        var choices = panelChoices(panel);
        var body = new URLSearchParams({
            action: 'clem_editor_review',
            post_id: String(config.postId),
            nonce: config.nonce
        });
        window.fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Review request failed');
                }
                return response.json();
            })
            .then(function (response) {
                if (sequence !== reviewSequence) {
                    return;
                }
                if (!response.success) {
                    throw new Error('Review request failed');
                }
                var editor = wp.data.select('core/editor');
                if (panel && panel.isConnected && !editor.isSavingPost()
                    && !editor.isEditedPostDirty() && panelChoices(panel) === choices) {
                    // Legacy metaboxes are not refreshed when Gutenberg saves a draft.
                    panel.innerHTML = response.data.html;
                }
                showWarning(response.data.names);
            })
            .catch(function () {
                if (sequence === reviewSequence) {
                    window.alert(config.failure);
                }
            });
    }

    function initialize() {
        if (config.initial.length) {
            var url = new URL(window.location.href);
            url.searchParams.delete('clem_review');
            window.history.replaceState(window.history.state, '', url.href);
            showWarning(config.initial);
        }
        if (!config.blockEditor || !window.wp || !wp.data) {
            return;
        }

        var saving = false;
        wp.data.subscribe(function () {
            var editor = wp.data.select('core/editor');
            if (!editor || !editor.isSavingPost) {
                return;
            }
            if (editor.isSavingPost()) {
                if (!saving && !editor.isAutosavingPost() && !editor.isPreviewingPost()) {
                    saving = true;
                    reviewSequence++;
                }
                return;
            }
            if (!saving) {
                return;
            }
            var editPost = wp.data.select('core/edit-post');
            if (editPost && editPost.isSavingMetaBoxes && editPost.isSavingMetaBoxes()) {
                return;
            }
            saving = false;
            if (editor.didPostSaveRequestSucceed() && !editor.didPostSaveRequestFail()) {
                checkSavedPost(reviewSequence);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initialize);
    } else {
        initialize();
    }
}());
