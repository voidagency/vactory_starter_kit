/**
 * @file
 * Runs js/variants/grid.js in a bare page, for GridTextPanelTest.
 *
 * Usage: node grid-harness.js <core drupal.js> <grid.js> <scenario JSON>.
 *
 * The page has one "#gallery-grid" element whose attributes are the ones the
 * widget template renders (scenario.attrs). The core drupal.js runs the
 * behaviors (Drupal.attachBehaviors()), as on a page. jQuery is a stub with
 * what grid.js calls: data() reads the data-* attributes as jQuery does, and
 * unitegallery() records its settings.
 *
 * Prints JSON: {errors: [messages], unitegallery: [settings of each call]}.
 */

'use strict';

const fs = require('fs');
const vm = require('vm');

const [drupalJs, gridJs, scenarioJson] = process.argv.slice(2);
const scenario = JSON.parse(scenarioJson);
const result = { errors: [], unitegallery: [] };

const gallery = { attrs: scenario.attrs || {} };

const fn = {};
function wrap(items) {
  const set = Object.create(fn);
  set.items = items;
  set.length = items.length;
  return set;
}
fn.data = function (name) {
  const attr = 'data-' + name.replace(/([A-Z])/g, '-$1').toLowerCase();
  const value = this.items[0].attrs[attr];
  if (value === undefined) {
    return undefined;
  }
  if (value === 'true') {
    return true;
  }
  if (value === 'false') {
    return false;
  }
  if (value === 'null') {
    return null;
  }
  if (value === '') {
    return '';
  }
  if (/^-?\d+$/.test(value)) {
    return Number(value);
  }
  return value;
};
fn.unitegallery = function (settings) {
  result.unitegallery.push(settings);
  return this;
};
function jQuery(selector) {
  if (selector === '#gallery-grid') {
    return wrap([gallery]);
  }
  return typeof selector === 'object' ? wrap([selector]) : wrap([]);
}
jQuery.fn = fn;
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

const page = {
  console,
  Proxy,
  Reflect,
  jQuery,
  setTimeout,
  clearTimeout,
  document: {},
  drupalSettings: {},
  once: function (id, selector) {
    const elements = selector === '#gallery-grid' ? [gallery] : [];
    return elements;
  },
};
page.window = page;
vm.createContext(page);
vm.runInContext(fs.readFileSync(drupalJs, 'utf8'), page, { filename: drupalJs });
page.Drupal.throwError = (error) => result.errors.push(String(error));

try {
  vm.runInContext(fs.readFileSync(gridJs, 'utf8'), page, { filename: gridJs });
  page.Drupal.attachBehaviors(page.document, page.drupalSettings);
}
catch (error) {
  result.errors.push(String(error));
}
process.stdout.write(JSON.stringify(result));
