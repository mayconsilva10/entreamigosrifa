/**
 * Gestão → Configurações: simulador ao vivo da tarifa de liberação com os valores digitados (antes de salvar).
 * x-data="platformFees"; regra salva em <script type="application/json" id="adm-platform-fees-data">{fee, feeMinimum, feeCapPercent, feeCurrency}.
 */
import { releaseFee } from './release-fee.js';

export default function platformFees({ locale }) {
    return () => {
        const rule = (() => {
            try {
                return JSON.parse(document.getElementById('adm-platform-fees-data')?.textContent || '{}');
            } catch {
                return {};
            }
        })();
        const feeCurrency = rule.feeCurrency || 'BRL';
        const money = new Intl.NumberFormat(locale, { style: 'currency', currency: feeCurrency });

        return {
            fee: String(rule.fee ?? 0),
            feeMinimum: String(rule.feeMinimum ?? 0),
            feeCapPercent: String(rule.feeCapPercent ?? 0),
            numbers: '1000',
            numberPrice: '5',
            currency: feeCurrency,

            get rule() {
                return {
                    fee: Number(this.fee) || 0,
                    feeMinimum: Number(this.feeMinimum) || 0,
                    feeCapPercent: Number(this.feeCapPercent) || 0,
                    feeCurrency,
                };
            },
            get result() {
                return releaseFee(this.rule, this.numbers, this.numberPrice, this.currency);
            },
            /** Sem mínimo nem teto: números × tarifa. */
            get base() {
                return releaseFee({ ...this.rule, feeMinimum: 0, feeCapPercent: 0 }, this.numbers, this.numberPrice, this.currency);
            },
            /** Com teto, sem mínimo. */
            get capped() {
                return releaseFee({ ...this.rule, feeMinimum: 0 }, this.numbers, this.numberPrice, this.currency);
            },
            /** "minimum" | "cap" | "base": qual regra definiu o valor. */
            get applied() {
                if (this.result > this.capped) {
                    return 'minimum';
                }
                return this.capped < this.base ? 'cap' : 'base';
            },
            get resultLabel() {
                return money.format(this.result);
            },
            get baseLabel() {
                return money.format(this.base);
            },
        };
    };
}
