function formatQuickFilterDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function getQuickDateRanges() {
    const today = new Date();
    today.setHours(0, 0, 0, 0);

    const makeRange = start => ({from: formatQuickFilterDate(start), to: formatQuickFilterDate(today)});
    const yesterday = new Date(today);
    yesterday.setDate(yesterday.getDate() - 1);
    const weekStart = new Date(today);
    weekStart.setDate(weekStart.getDate() - ((weekStart.getDay() + 6) % 7));
    const monthStart = new Date(today);
    monthStart.setDate(1);
    const yearStart = new Date(today);
    yearStart.setMonth(0, 1);
    const last7Days = new Date(today);
    last7Days.setDate(last7Days.getDate() - 6);
    const last30Days = new Date(today);
    last30Days.setDate(last30Days.getDate() - 29);

    return {
        today: makeRange(today),
        yesterday: {from: formatQuickFilterDate(yesterday), to: formatQuickFilterDate(yesterday)},
        'this-week': makeRange(weekStart),
        'this-month': makeRange(monthStart),
        'this-year': makeRange(yearStart),
        'last-7-days': makeRange(last7Days),
        'last-30-days': makeRange(last30Days)
    };
}

document.querySelectorAll('form[data-quick-date-filter]').forEach(form => {
    const fromInput = form.querySelector('input[name="from"]');
    const toInput = form.querySelector('input[name="to"]');
    const buttons = form.querySelectorAll('.quick-date-btn');
    const ranges = getQuickDateRanges();

    buttons.forEach(button => {
        const range = ranges[button.dataset.range];
        const isActive = range && range.from === fromInput.value && range.to === toInput.value;
        button.classList.toggle('active', Boolean(isActive));
        button.setAttribute('aria-pressed', String(Boolean(isActive)));
        button.addEventListener('click', () => {
            if (!range) {
                console.error(`Unknown quick date range: ${button.dataset.range}`);
                return;
            }
            fromInput.value = range.from;
            toInput.value = range.to;
            form.submit();
        });
    });
});
