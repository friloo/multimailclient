// Einstiegspunkt. Wird mit ?v=<Version> geladen (Cache-Busting); alle anderen Module
// importieren sich gegenseitig OHNE Query, damit jedes Modul nur einmal existiert.
import { boot } from './app.js';

boot();
