'use strict';

const assert = require('assert');
const travel = require('../../public/js/admin-vehicles.js');

assert.strictEqual(travel.driveMinutesLabel('~27 min'), '27');
assert.strictEqual(travel.driveMinutesLabel('~26 min'), '26');
assert.strictEqual(travel.driveMinutesLabel('~53 min'), '53');
assert.strictEqual(travel.driveMinutesLabel('~54 min round trip'), '54');
assert.strictEqual(travel.driveMinutesLabel('~1 hr 5 min'), '65');
assert.strictEqual(travel.driveMinutesLabel('~2 hr round trip'), '120');
assert.strictEqual(travel.driveMinutesLabel(''), '');
assert.strictEqual(travel.driveMinutesLabel(null), '');

const html = travel.renderTravelBreakdown({
  one_way_km: 38.7,
  return_km: 37.2,
  round_trip_km: 75.9,
  outbound_duration_text: '~27 min',
  return_duration_text: '~26 min',
  duration_text: '~53 min round trip',
  outbound_fuel_cost_formatted: 'CA$8.12',
  return_fuel_cost_formatted: 'CA$7.81',
  fuel_cost_formatted: 'CA$15.93',
  vehicle_name: 'Work Van',
  fuel_consumption: 14,
  gas_price: 1.5,
});

assert.ok(html.includes('>Min drive<'), 'column is Min drive');
assert.ok(!html.includes('Drive time'), 'Drive time label is gone');
assert.ok(html.includes('>Distance<') && html.includes('>Fuel cost<'), 'distance and fuel columns stay');
assert.ok(html.includes('>Outbound<') && html.includes('>Return<') && html.includes('>Total<'));
assert.ok(!html.includes('Home → project') && !html.includes('Project → home'), 'leg sub-labels are removed');
assert.ok(!html.includes('cp-travel-breakdown__leg-sub'));
assert.ok(!html.includes('round trip') && !html.includes('~') && !html.includes(' min'), 'drive cells are numbers only');
assert.ok(html.includes('>27<') && html.includes('>26<') && html.includes('>53<'));
assert.ok(html.includes('38.7 km') && html.includes('37.2 km') && html.includes('75.9 km'));
assert.ok(html.includes('CA$8.12') && html.includes('CA$15.93'));

console.log('admin-travel-breakdown.test.js: ok');
