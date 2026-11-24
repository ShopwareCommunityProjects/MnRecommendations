/*
 * Administration entry point. Each area lives in its own directory:
 *   module/mn-recommendations  setups module and placements tab
 *   extension                  product and category assignment cards
 *   cms                        Shopping Experiences element and block
 *   box-settings               shared product box editor (element config, placements tab)
 *   statistics-chart           chart of the statistics tab (FEAT-0004)
 */
import './box-settings';
import './statistics-chart';
import './module/mn-recommendations';
import './extension';
import './cms';
