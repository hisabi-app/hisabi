import numbro from 'numbro';

export const getAppCurrency = () => {
    return window ? window.AppCurrency : ''
}

export const formatNumber = (number, format = '(0[.]000a)') => {
    numbro.setDefaults({ thousandSeparated: true, })

    const num = numbro(number)

    if(! format) {
        return num.format()
    }

    return num.format(format)
}

export const animateRowItem = (id, animation = 'updated', callback = null) => {
    let rowItem = document.getElementById('item-' + id);

    if(! rowItem) { return; }
    
    rowItem.classList.remove(animation);
    
    setTimeout(() => {
        rowItem.classList.add(animation); 
        if(callback != null) {
            setTimeout(callback, 500);
        }
    }, 50);
}

export const cutString = (stringValue, upTo) => {
    if(stringValue.length > upTo) {
        return stringValue.substr(0, upTo) + '...'
    }

    return stringValue
}

const htmlEntities = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }

// For text that a library writes with innerHTML, like chart tooltips
export const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => htmlEntities[char])
