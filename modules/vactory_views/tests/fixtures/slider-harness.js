/**
 * @file
 * Runs assets/js/slider.js in a bare page, for SliderScriptTest.
 *
 * Usage: node slider-harness.js <core drupal.js> <slider.js> <scenario JSON>.
 *
 * The page has one ".vactory-slider" element with four items (more than the
 * three shown on a desktop, so the script starts Slick). The scenario says
 * what the front theme provides:
 * - vars: Drupal.vars.vactory ({is_rtl: true}), or null when absent;
 * - button: Drupal.theme.vButtonMarkup, as the vactory theme defines it;
 * - slick: $.fn.slick (records its calls).
 *
 * The core drupal.js runs the behaviors (Drupal.attachBehaviors()), as on a
 * page. It reports an error of a behavior through Drupal.throwError(), which
 * the harness records. jQuery is a stub with what slider.js calls.
 *
 * Prints JSON: {errors: [messages], slick: [settings of each call]}.
 */

'use strict';

const fs = require('fs');
const vm = require('vm');

const [drupalJs, sliderJs, scenarioJson] = process.argv.slice(2);
const scenario = JSON.parse(scenarioJson);
const result = { errors: [], slick: [] };

const slider = {
  attrs: { 'data-settings': JSON.stringify({ responsive: { breakpoint: 992, settings: { slidesToShow: 2 } } }) },
  classes: [],
  children: [{}, {}, {}, {}],
};

const fn = {};
function wrap(items) {
  const set = Object.create(fn);
  set.items = items;
  set.length = items.length;
  return set;
}
fn.each = function (callback) {
  this.items.forEach((item, i) => callback.call(item, i, item));
  return this;
};
fn.attr = function (name) {
  return this.items[0].attrs[name];
};
fn.next = () => wrap([]);
fn.find = function (selector) {
  return selector.trim() === '> *' ? wrap(this.items[0].children) : wrap([]);
};
fn.hasClass = function (name) {
  return this.items[0].classes.includes(name);
};
fn.resize = function () {
  return this;
};
function jQuery(selector) {
  if (selector === '.vactory-slider') {
    return wrap([slider]);
  }
  return typeof selector === 'object' ? wrap([selector]) : wrap([]);
}
jQuery.fn = fn;
// Like jQuery.extend(): undefined values are not copied.
jQuery.extend = (target, ...sources) => {
  sources.forEach((source) => {
    Object.keys(source).forEach((key) => {
      if (source[key] !== undefined) {
        target[key] = source[key];
      }
    });
  });
  return target;
};
if (scenario.slick) {
  fn.slick = function (settings) {
    result.slick.push(settings);
    return this;
  };
}

const page = {
  console,
  Proxy,
  Reflect,
  jQuery,
  setTimeout,
  clearTimeout,
  matchMedia: () => ({ matches: false }),
  document: { documentElement: { dir: scenario.rtl ? 'rtl' : 'ltr' } },
  drupalSettings: {},
};
page.window = page;
vm.createContext(page);
vm.runInContext(fs.readFileSync(drupalJs, 'utf8'), page, { filename: drupalJs });
page.Drupal.throwError = (error) => result.errors.push(String(error));

if (scenario.vars) {
  page.Drupal.vars = { vactory: scenario.vars };
}
if (scenario.button) {
  // As the vactory theme defines it (assets/js/vactory.script.js).
  page.Drupal.theme.vButtonMarkup = (button) => '<button type="button" class="' + button.css + '" aria-label="' + button.ariaLabel + '"><i class="' + button.icon + '"></i></button>';
}

try {
  vm.runInContext(fs.readFileSync(sliderJs, 'utf8'), page, { filename: sliderJs });
  page.Drupal.attachBehaviors(page.document, page.drupalSettings);
}
catch (error) {
  result.errors.push(String(error));
}
process.stdout.write(JSON.stringify(result));
