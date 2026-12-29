// Shadow DOM の中の <link rel="stylesheet"> が、厳しい CSP の下で読めるかを確認する部品
window.__probe = { violations: [], loaded: false };
document.addEventListener('securitypolicyviolation', (e) => {
    window.__probe.violations.push({ directive: e.violatedDirective, blocked: e.blockedURI, sample: e.sample ?? '' });
});

class CspProbe extends HTMLElement {
    connectedCallback() {
        const root = this.attachShadow({ mode: 'open' });
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = new URL('probe.css', import.meta.url).href;
        link.addEventListener('load', () => {
            const mark = document.createElement('span');
            mark.className = 'mark';
            mark.textContent = 'loaded';
            root.append(mark);
            window.__probe.loaded = true;
        });
        link.addEventListener('error', () => { window.__probe.error = true; });
        root.append(link);
    }
}

// 比べ：nonce のない <style> を Shadow DOM に置く（CSP が効いていれば止まる）
class CspProbeInline extends HTMLElement {
    connectedCallback() {
        const root = this.attachShadow({ mode: 'open' });
        const style = document.createElement('style');
        style.textContent = '.inline { color: rgb(9, 8, 7); }';
        const mark = document.createElement('span');
        mark.className = 'inline';
        mark.textContent = 'inline';
        root.append(style, mark);
    }
}

customElements.define('csp-probe', CspProbe);
customElements.define('csp-probe-inline', CspProbeInline);
