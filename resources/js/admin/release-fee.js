/**
 * Tarifa de liberação — espelho de PlatformSetting::releaseFeeFor() (sem dependências: o teste PHP roda este arquivo no Node).
 * números × tarifa, limitada ao teto (% do valor total da rifa, só na moeda da tarifa) e nunca abaixo do mínimo.
 *
 * @param {{fee: number, feeMinimum: number, feeCapPercent: number, feeCurrency?: string}} rule
 * @param {number} numbers
 * @param {number} numberPrice
 * @param {string} currency
 * @returns {number}
 */
export function releaseFee(rule, numbers, numberPrice, currency) {
    const count = Math.max(0, Math.trunc(Number(numbers) || 0));
    const price = Number(numberPrice) || 0;
    const capPercent = Math.max(0, Number(rule.feeCapPercent) || 0);
    let fee = count * Math.max(0, Number(rule.fee) || 0);

    if (capPercent > 0 && price > 0 && currency === (rule.feeCurrency || 'BRL')) {
        fee = Math.min(fee, (count * price * capPercent) / 100);
    }

    return Math.round((Math.max(fee, Math.max(0, Number(rule.feeMinimum) || 0)) + Number.EPSILON) * 100) / 100;
}
