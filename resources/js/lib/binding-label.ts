/**
 * QA 21 Dec (Lakshmi FL-02): a "Fill from" choice in plain words ("Seller names (all)", not "seller.names"). The
 * Forms page passes the words in (binding_labels); anything not listed shows as it is.
 */
let labels: Record<string, string> = {};

export function setBindingLabels(next: Record<string, string> | undefined) {
    if (next) {
        labels = next;
    }
}

export function bindingLabel(key: string): string {
    return labels[key] ?? key;
}
