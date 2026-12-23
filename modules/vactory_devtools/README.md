# Vactory devtools
Enable all necessary dev modules, this is a non production contrib module.

### Installation
`drush en vactory_devtools -y`

### Dependencies
Installed when present in the code base; the others are skipped with a warning.
The profile does not install devel, twig_vardumper, styleguide, webprofiler,
modules_weight nor module_filter: add the wanted ones to the require-dev of the
project (`composer require --dev drupal/devel:^5.5 …`). Never in production.

- devel
- devel_generate
- twig_vardumper
- webprofiler
- modules_weight
- security_review
- views_ui
- features_ui
- field_ui
- stage_file_proxy
- module_filter
- styleguide
