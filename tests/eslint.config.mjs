// Prüfregeln für die Oberfläche (assets/js). Ziel sind echte Fehler, nicht Stilfragen:
// z. B. „Cannot access 't' before initialization“ (1.6.5) – eine lokale Variable verdeckte die Übersetzungsfunktion t().
import js from '@eslint/js';
import globals from 'globals';

export default [
  js.configs.recommended,
  {
    files: ['assets/js/**/*.js'],
    ignores: ['assets/js/vendor/**'],
    languageOptions: {
      ecmaVersion: 2023,
      sourceType: 'module',
      globals: { ...globals.browser },
    },
    rules: {
      // Verwendung vor der Deklaration (zeitliche Totzone) – genau der Fehler aus 1.6.5
      'no-use-before-define': ['error', { functions: false, classes: true, variables: false, allowNamedExports: true }],
      // Lokale Namen, die Importe oder äußere Variablen verdecken
      'no-shadow': ['error', { builtinGlobals: false, hoist: 'functions-and-types', ignoreOnInitialization: true }],
      'no-unused-vars': ['error', { args: 'none', caughtErrors: 'none', ignoreRestSiblings: true }],
      'no-empty': ['error', { allowEmptyCatch: true }],
    },
  },
  {
    files: ['assets/js/sw.js'],
    languageOptions: { sourceType: 'script', globals: { ...globals.serviceworker } },
  },
];
