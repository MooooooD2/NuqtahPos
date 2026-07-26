export interface LandingCurrency {
  code: string
  ar: string
  en: string
}

export const LANDING_CURRENCIES: LandingCurrency[] = [
  { code: 'EGP', ar: 'ج.م', en: 'EGP' },
  { code: 'USD', ar: '$',   en: '$' },
  { code: 'SAR', ar: 'ر.س', en: 'SAR' },
  { code: 'AED', ar: 'د.إ', en: 'AED' },
  { code: 'KWD', ar: 'د.ك', en: 'KWD' },
  { code: 'QAR', ar: 'ر.ق', en: 'QAR' },
  { code: 'BHD', ar: 'د.ب', en: 'BHD' },
  { code: 'OMR', ar: 'ر.ع', en: 'OMR' },
  { code: 'JOD', ar: 'د.أ', en: 'JOD' },
]

export function currencyLabel(code: string | undefined, isAr: boolean): string {
  const found = LANDING_CURRENCIES.find((c) => c.code === code)
  return found ? (isAr ? found.ar : found.en) : (code || 'EGP')
}
