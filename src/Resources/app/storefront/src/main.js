import MnRecommendationWidget from './mn-recommendation-widget/mn-recommendation-widget.plugin';
import MnRecentlyViewed from './mn-recently-viewed/mn-recently-viewed.plugin';

const { PluginManager } = window;

// Fills placeholders of shopper-specific recommendations from the uncached widget route.
PluginManager.register('MnRecommendationWidget', MnRecommendationWidget, '[data-mn-recommendation-widget]');
// Records product views (with consent) and clears the list when consent is revoked.
PluginManager.register('MnRecentlyViewed', MnRecentlyViewed, '[data-mn-recently-viewed]');
