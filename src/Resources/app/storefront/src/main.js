import MnRecommendationWidget from './mn-recommendation-widget/mn-recommendation-widget.plugin';
import MnRecentlyViewed from './mn-recently-viewed/mn-recently-viewed.plugin';
import MnRecommendationTabs from './mn-recommendation-tabs/mn-recommendation-tabs.plugin';
import MnRecommendationTracking from './mn-recommendation-tracking/mn-recommendation-tracking.plugin';

const { PluginManager } = window;

// Tabs of the element (registered first: it also tidies tabs whose placeholder was removed during start-up).
PluginManager.register('MnRecommendationTabs', MnRecommendationTabs, '[data-mn-recommendation-tabs]');
// Fills placeholders of shopper-specific recommendations from the uncached widget route.
PluginManager.register('MnRecommendationWidget', MnRecommendationWidget, '[data-mn-recommendation-widget]');
// Records product views (with consent) and clears the list when consent is revoked.
PluginManager.register('MnRecentlyViewed', MnRecentlyViewed, '[data-mn-recently-viewed]');
// Counts impressions, clicks and add to cart of recommendations (mounted only where counting is on).
PluginManager.register('MnRecommendationTracking', MnRecommendationTracking, '[data-mn-recommendation-tracking]');
