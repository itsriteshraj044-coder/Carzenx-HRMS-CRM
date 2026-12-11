/** Carzenx Business Suite design tokens. Build: npm run build:css */
const colors = ['slate', 'gray', 'blue', 'indigo', 'violet', 'amber', 'orange', 'red', 'green', 'emerald', 'teal', 'cyan', 'sky', 'lime'];
module.exports = {
  darkMode: 'class',
  content: ['./app/**/*.php', './public/assets/js/app.js'],
  safelist: [
    ...colors.flatMap((c) => [`bg-${c}-500`, `bg-${c}-50`, `text-${c}-700`, `border-${c}-200`, `dark:bg-${c}-500/10`, `dark:text-${c}-300`]),
  ],
  theme: {
    extend: {
      fontFamily: { sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'Segoe UI', 'Roboto', 'sans-serif'] },
      colors: {
        brand: { 50: '#eef3ff', 100: '#dbe5ff', 200: '#bccdff', 300: '#8eaaff', 400: '#5a7dff', 500: '#2f56ff', 600: '#1248ff', 700: '#0d37d6', 800: '#112fab', 900: '#142d86', 950: '#0f1c52' },
        accent: { 50: '#fff1f2', 100: '#ffe1e3', 500: '#ff1825', 600: '#e5101c', 700: '#c00b16' },
        ink: { DEFAULT: '#07090f', 50: '#f6f7f9', 100: '#eceef2', 200: '#d5d9e2', 300: '#b0b7c6', 400: '#8590a5', 500: '#66718a', 600: '#515a71', 700: '#424a5c', 800: '#2a2f3b', 900: '#161a23', 950: '#07090f' },
      },
      boxShadow: {
        card: '0 1px 2px rgba(16,24,40,.04), 0 1px 3px rgba(16,24,40,.06)',
        pop: '0 12px 32px -8px rgba(16,24,40,.18), 0 4px 8px -4px rgba(16,24,40,.08)',
      },
      borderRadius: { xl: '0.875rem', '2xl': '1.125rem' },
      keyframes: {
        shimmer: { '100%': { transform: 'translateX(100%)' } },
        'fade-up': { '0%': { opacity: 0, transform: 'translateY(6px)' }, '100%': { opacity: 1, transform: 'none' } },
      },
      animation: { 'fade-up': 'fade-up .28s ease-out both' },
    },
  },
  plugins: [require('@tailwindcss/forms')],
};
