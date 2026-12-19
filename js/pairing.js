(() => {
	'use strict'
	function init() {
		const form = document.getElementById('pcloud-pairing')
		if (!form) return
		let busy = false
		let stopped = false
		let timer
		let delay = 5000

		async function poll() {
			if (busy || stopped || document.hidden) return
			busy = true
			clearTimeout(timer)
			try {
				const response = await fetch(form.dataset.pollUrl, {
					method: 'POST',
					body: new FormData(form),
					headers: { Accept: 'application/json' },
					credentials: 'same-origin',
					cache: 'no-store',
					mode: 'same-origin',
				})
				if (!response.ok) throw new Error('Polling failed')
				const { status } = await response.json()
				if (['connected', 'failed', 'stale'].includes(status)) {
					if (!stopped) window.location.reload()
					return
				}
				delay = 5000
			} catch {
				delay = Math.min(delay * 2, 30000)
			} finally {
				busy = false
			}
			if (!stopped) timer = setTimeout(poll, delay)
		}

		form.addEventListener('submit', () => {
			stopped = true
			clearTimeout(timer)
		})
		document.addEventListener('visibilitychange', poll)
		timer = setTimeout(poll, delay)
	}
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init)
	else init()
})()
