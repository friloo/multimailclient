// MultiMailClient – Bausteine, die alle Einstellungsbereiche teilen.
import { h } from './lib.js';

export const field = (label, input, hint) => h('label', { class: 'field' }, h('span', { class: 'field-label' }, label), input, hint ? h('small', { class: 'hint' }, hint) : null);
export const check = (label, input, hint) => h('label', { class: 'check' }, input, h('span', null, label, hint ? h('small', { class: 'hint block' }, hint) : null));
export const card = (title, ...children) => h('section', { class: 'card' }, title ? h('h2', null, title) : null, ...children);
