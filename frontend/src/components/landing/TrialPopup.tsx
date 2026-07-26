import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { useTranslation } from 'react-i18next'
import { motion, AnimatePresence } from 'framer-motion'
import { ArrowRight, Sparkles, X } from 'lucide-react'

const DISMISS_KEY = 'pos-trial-popup-dismissed-until'
const SHOW_DELAY_MS = 1000
const DISMISS_HOURS = 24

export default function TrialPopup() {
  const { t } = useTranslation()
  const [open, setOpen] = useState(false)

  useEffect(() => {
    const dismissedUntil = Number(localStorage.getItem(DISMISS_KEY) ?? 0)
    if (dismissedUntil > Date.now()) return

    const timer = setTimeout(() => setOpen(true), SHOW_DELAY_MS)
    return () => clearTimeout(timer)
  }, [])

  const dismiss = () => {
    localStorage.setItem(DISMISS_KEY, String(Date.now() + DISMISS_HOURS * 60 * 60 * 1000))
    setOpen(false)
  }

  return (
    <AnimatePresence>
      {open && (
        <motion.div
          className="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm"
          initial={{ opacity: 0 }}
          animate={{ opacity: 1 }}
          exit={{ opacity: 0 }}
          onClick={(e) => { if (e.target === e.currentTarget) dismiss() }}
        >
          <motion.div
            className="relative w-full max-w-md overflow-hidden rounded-3xl bg-white shadow-2xl"
            initial={{ opacity: 0, scale: 0.95, y: 16 }}
            animate={{ opacity: 1, scale: 1, y: 0 }}
            exit={{ opacity: 0, scale: 0.95, y: 16 }}
            transition={{ duration: 0.25, ease: [0.22, 1, 0.36, 1] }}
          >
            <div className="relative bg-gradient-to-br from-primary-600 via-primary-700 to-[#132a4c] px-7 pb-8 pt-7 text-center">
              <button
                type="button"
                onClick={dismiss}
                className="absolute end-3 top-3 flex h-8 w-8 items-center justify-center rounded-full text-white/70 transition-colors hover:bg-white/10 hover:text-white"
                aria-label="Close"
              >
                <X className="h-4 w-4" />
              </button>
              <div className="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-white/15 backdrop-blur">
                <Sparkles className="h-6 w-6 text-white" />
              </div>
              <h2 className="text-xl font-extrabold leading-snug text-white">{t('landing.popup.title')}</h2>
              <p className="mt-2 text-sm text-primary-100">{t('landing.popup.subtitle')}</p>
            </div>

            <div className="px-7 py-6">
              <ul className="space-y-3">
                {(['feature1', 'feature2', 'feature3'] as const).map((key) => (
                  <li key={key} className="flex items-start gap-2.5 text-sm text-slate-700">
                    <span className="mt-0.5 text-primary-600">✔</span>
                    <span>{t(`landing.popup.${key}`)}</span>
                  </li>
                ))}
              </ul>

              <p className="mt-4 text-xs text-slate-500">{t('landing.popup.note')}</p>
              <p className="mt-1 text-xs font-medium text-amber-600">{t('landing.popup.limited_time')}</p>

              <div className="mt-6 flex flex-col gap-2.5">
                <Link
                  to="/register"
                  onClick={dismiss}
                  className="flex w-full items-center justify-center gap-2 rounded-xl bg-primary-600 py-3 text-sm font-semibold text-white shadow-lg shadow-primary-600/25 transition-all hover:bg-primary-700"
                >
                  {t('landing.popup.cta_primary')}
                  <ArrowRight className="h-3.5 w-3.5 rtl:rotate-180" />
                </Link>
                <a
                  href="#pricing"
                  onClick={dismiss}
                  className="flex w-full items-center justify-center rounded-xl py-2.5 text-sm font-medium text-slate-500 transition-colors hover:text-slate-900"
                >
                  {t('landing.popup.cta_secondary')}
                </a>
              </div>
            </div>
          </motion.div>
        </motion.div>
      )}
    </AnimatePresence>
  )
}
