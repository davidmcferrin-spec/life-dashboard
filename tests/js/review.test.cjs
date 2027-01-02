'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const Review = require('../../public/assets/js/review.js');

test('salt differs even when a substitution is approved', () => {
    assert.equal(Review.saltDiffers('Dry Roasted Peanuts, Unsalted', 'Planters Dry Roasted Peanuts, Lightly Salted'), true);
    assert.equal(Review.saltDiffers('Late July Sea Salt Tortilla Chips', 'Siete Grain Free Tortilla Chips'), false);
});

test('missing approval is Unknown and declined is Declined', () => {
    assert.equal(Review.approvalLabel({ substituted: true, approved: null }).text, 'Unknown');
    assert.equal(Review.approvalLabel({ substituted: true, approved: false }).text, 'Declined');
    assert.equal(Review.approvalLabel({ substituted: true, approved: true }).text, 'Approved');
});

test('purge stays off until the trip name matches exactly', () => {
    assert.equal(Review.purgeReady('Chicago, Jan', 'Chicago, Jan 15'), false);
    assert.equal(Review.purgeReady('Chicago, Jan 15', 'Chicago, Jan 15'), true);
});

test('manual workouts keep the always-kept label source', () => {
    assert.equal(Review.sourceName('manual'), 'Typed in');
    assert.equal(Review.sourceClass('manual'), 'mn');
});

test('counts use the singular for one', () => {
    assert.equal(Review.count(1, 'line'), '1 line');
    assert.equal(Review.count(2, 'line'), '2 lines');
    assert.equal(Review.count(1, 'cluster'), '1 cluster');
});
