/**
 * @file
 * Runs assets/js/masonry.js in a bare page, for MasonryScriptTest.
 *
 * Usage: node masonry-harness.js <core drupal.js> <masonry.js> <scenario JSON>.
 *
 * The page has one ".vactory-masonry" element, as the style "Masonry" of a
 * view renders it. The scenario says:
 * - masonry: the front theme provides $.fn.masonry (records its calls);
 * - settings: the "data-settings" attribute of the element (string), or
 *   absent when the key is not set.
 *
 * The core drupal.js runs the behaviors (Drupal.attachBehaviors()), as on a
 * page. It reports an error of a behavior through Drupal.throwError(), which
 * the harness records. jQuery is a stub with what masonry.js calls.
 *
 * Prints JSON: {errors: [messages], masonry: [settings of each call]}.
 */

'use strict';

const fs = require('fs');
const vm = require('vm');

const [drupalJs, masonryJs, scenarioJson] = process.argv.slice(2);
const scenario = JSON.parse(scenarioJson);
const result = { errors: [], masonry: [] };

const grid = { attrs: {} };
if (typeof scenario.settings === 'string') {
  grid.attrs['data-settings'] = scenario.settings;
}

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
function jQuery(selector) {
  if (selector === '.vactory-masonry') {
    return wrap([grid]);
  }
  return typeof selector === 'object' ? wrap([selector]) : wrap([]);
}
jQuery.fn = fn;
// Like jQuery.extend(): undefined values are not copied.
jQuery.extend = (target, ...sources) => {
  sources.forEach((source) => {
    Object.keys(source || {}).forEach((key) => {
      if (source[key] !== undefined) {
        target[key] = source[key];
      }
    });
  });
  return target;
};
if (scenario.masonry) {
  fn.masonry = function (settings) {
    if (this.items.length) {
      result.masonry.push(settings === undefined ? null : settings);
    }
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
  document: {},
  drupalSettings: {},
};
page.window = page;
vm.createContext(page);
vm.runInContext(fs.readFileSync(drupalJs, 'utf8'), page, { filename: drupalJs });
page.Drupal.throwError = (error) => result.errors.push(String(error));

try {
  vm.runInContext(fs.readFileSync(masonryJs, 'utf8'), page, { filename: masonryJs });
  page.Drupal.attachBehaviors(page.document, page.drupalSettings);
}
catch (error) {
  result.errors.push(String(error));
}
process.stdout.write(JSON.stringify(result));
