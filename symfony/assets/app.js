import './stimulus_bootstrap.js';
import { bindSeriesSearch } from './series_search.js';

// Turbo replaces the body on navigation, including when restoring a cached page.
function initSeriesSearch() {
    bindSeriesSearch(document.querySelectorAll('[data-series-search-user]'));
}
initSeriesSearch();
document.addEventListener('turbo:render', initSeriesSearch);
/*
 * Welcome to your app's main JavaScript file!
 *
 * This file will be included onto the page via the importmap() Twig function,
 * which should already be in your base.html.twig.
 */
import './styles/app.css';

