/**
 * QA 21 Dec (Lakshmi B107): stored values shown as words people use: "realtor_com" is "Realtor.com", "open_house" is
 * "Open house". Anything not listed gets its underscores turned to spaces and a capital first letter.
 */
const NAMES: Record<string, string> = {
    realtor_com: 'Realtor.com',
    homes_com: 'Homes.com',
    zillow: 'Zillow',
    facebook: 'Facebook',
    google: 'Google',
    sphere: 'Sphere (people you know)',
    sign: 'Yard sign',
    manual: 'Added by hand',
    import: 'Imported',
};

export function words(value: string | null | undefined): string {
    if (!value) {
        return '';
    }
    if (NAMES[value]) {
        return NAMES[value];
    }
    const plain = value.replace(/_/g, ' ');

    return plain.charAt(0).toUpperCase() + plain.slice(1);
}
