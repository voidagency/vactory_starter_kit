# Vactory Mailchimp

Newsletter subscription with Mailchimp: theme of the `mailchimp_signup` block
`vactory_mailchimp_newsletter`, and the dynamic field platform
`vactory_mailchimp` (widget `mailchimp_simple`, list chosen in the widget).

The subscription endpoint of the module (route `vactory_mailchimp.api`) was
removed in 3.4.2 (Redmine #71361): no front called it. Subscribe through a `mailchimp_signup` form, or a webform
with a Mailchimp handler.
