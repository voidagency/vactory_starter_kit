(function ($, Drupal, drupalSettings) {
	Drupal.behaviors.vactory_form_autosave = {
		attach: function (context, settings) {
			if (context !== document) {
				return;
			}
			const concernedForms = $('form.form-autosave');
			concernedForms.each(function (index, form) {
				// Load form draft if exist.
				const form_id = $(this).attr('data-real-fid');
				const data = drupalSettings.vactory_form_autosave[form_id].data;
				if (data) {
					$(form).values(JSON.parse(data));
				}
			});
			concernedForms.change(function (e) {
				// Update form draft whenever it is changed.
				const values = $(this).values();
				const formId = $(this).attr('data-real-fid');
				// The route asks for the CSRF token of the session (Redmine #71360).
				csrfToken().then(function (token) {
					return $.ajax({
						type: 'POST',
						url: Drupal.url('vactory-form-autosave/update'),
						headers: {'X-CSRF-Token': token},
						data: {
							formData: JSON.stringify(values),
							formId: formId,
						},
					});
				});
			});
		}
	};

	// CSRF token of the session, fetched once.
	let tokenRequest = null;
	function csrfToken() {
		if (!tokenRequest) {
			tokenRequest = $.get(Drupal.url('session/token'));
		}
		return tokenRequest;
	}

	// jQuery plugin to get/update form data.
	$.fn.values = function(data) {
		const els = $(this).find(':input').get();
		if(typeof data != 'object') {
			// return all data
			data = {};
			$.each(els, function() {
				if (
					this.name && !this.disabled && (
						this.checked ||
						/select|textarea/i.test(this.nodeName) ||
						/text|hidden|email|date|file|number|tel|time/i.test(this.type)
					)) {
					data[this.name] = $(this).val();
				}
			});
			return data;
		} else {
			$.each(els, function() {
				if (this.name && data[this.name]) {
					if(this.type === 'checkbox' || this.type === 'radio') {
						$(this).attr("checked", (data[this.name] === $(this).val()));
					} else {
						$(this).val(data[this.name]);
					}
				}
			});
			return $(this);
		}
	};

})(jQuery, Drupal, drupalSettings);