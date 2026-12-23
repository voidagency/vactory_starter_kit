(function ($, Drupal, drupalSettings) {
    Drupal.behaviors.vactoryContentInlineEditFetch = {
        saveData: function (
            nodeId,
            paragraphId,
            updatedData,
            onSuccess,
            onError
        ) {
            // The save route requires the CSRF token of the session.
            $.get(Drupal.url("session/token"))
                .done(function (token) {
                    $.ajax({
                        url: "/vactory-content-inline-edit/save",
                        method: "POST",
                        contentType: "application/json", // Set the content type to JSON
                        dataType: "json",
                        headers: { "X-CSRF-Token": token },
                        data: JSON.stringify({
                            nodeId: nodeId,
                            paragraphId: paragraphId,
                            updatedData: updatedData,
                        }),
                        success: onSuccess,
                        error: onError,
                    });
                })
                .fail(onError);
        },
    };
})(jQuery, Drupal, drupalSettings);
