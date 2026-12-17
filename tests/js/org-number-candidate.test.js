/**
 * TWO-27751: a `dni` that holds no organisation number, such as the company
 * name some shops keep there, is never adopted as one at submit. The buyer is
 * asked to pick their company instead, as when no number is known.
 */

'use strict';

const {
    loadCompanySearch,
    buildAddressesStep,
    stubAjax,
    releaseWidgets,
    DNI_COUNTRY_ID
} = require('./ps-harness');

const NAME = 'Examplebakery';

let TwoCompanySearch;
let $;
let ajax;

beforeEach(() => {
    const loaded = loadCompanySearch();
    TwoCompanySearch = loaded.TwoCompanySearch;
    $ = loaded.$;
    ajax = stubAjax($);
    window.twopayment = {
        checkout_host: 'https://api.example.test',
        countries: { 17: 'gb', 8: 'fr', 1: 'de', 6: 'es', 144: 'mx' }
    };
});

afterEach(() => {
    releaseWidgets($);
    ajax.restore();
    document.body.innerHTML = '';
    delete window.twopayment;
});

describe('the organisation-number candidate rule', () => {
    test.each([
        ['Example Trading Ltd', 'Other Name', false, 'a company name is rejected'],
        ['Examplebakery', 'Examplebakery', false, 'a one-word company name is rejected'],
        ['Examplebakery', 'Examplebakery BV', false, 'a word with no digit is rejected'],
        ['12345678', 'Example BV', true, 'a NL KVK number is kept'],
        ['123456789', 'Example AS', true, 'a NO organisation number is kept'],
        ['SC123456', 'Example Ltd', true, 'a GB company number is kept'],
        ['HRB 12345', 'Example GmbH', true, 'a DE register number is kept'],
        ['TWO:abc', 'Example', true, 'a TWO: identifier is kept'],
        ['two:abc', 'Example', true, 'a lower-case two: identifier is kept'],
        ['', 'Example', false, 'empty is rejected'],
        ['   ', 'Example', false, 'whitespace only is rejected'],
        ['12345678', '12345678', false, 'digits equal to the company name are rejected'],
        [' 12345678 ', '12345678', false, 'digits equal to the name after trimming are rejected'],
        ['Ab12345', 'AB12345', false, 'the name comparison ignores case']
    ])('%s beside %s -> %s (%s)', (candidate, name, expected) => {
        expect(window.TwoCompanyNumber.isUsableCandidate(candidate, name)).toBe(expected);
    });
});

describe('TWO-27751: submit-time adoption of `dni`', () => {
    test.each([
        [NAME, '', 'the company name in dni is not adopted'],
        ['12345678', '12345678', 'control: a real number in dni is adopted']
    ])('dni %s -> companyid "%s" (%s)', (dni, expected) => {
        buildAddressesStep({ editing: 'delivery', countryId: DNI_COUNTRY_ID, company: NAME, dni: dni });
        const search = new TwoCompanySearch({
            checkoutHost: 'https://api.example.test',
            addressLookupEnabled: true
        });

        search.syncOrganizationToAddressIdentifiers();

        expect($("input[name='companyid']").val()).toBe(expected);
        expect($("input[name='dni']").val()).toBe(dni);
    });
});
