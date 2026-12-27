;(function () {
  try {
    var stored = localStorage.getItem('veyralife-theme')
    var theme =
      stored === 'light' || stored === 'dark'
        ? stored
        : window.matchMedia('(prefers-color-scheme: dark)').matches
          ? 'dark'
          : 'light'
    document.documentElement.dataset.theme = theme
    var lang = localStorage.getItem('veyralife-language')
    if (lang === 'en' || lang === 'es' || lang === 'pt') {
      document.documentElement.lang = lang
    }
  } catch (error) {
    document.documentElement.dataset.theme = 'light'
  }
})()
