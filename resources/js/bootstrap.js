let apexChartsPromise = null;

/**
 * Lazily load ApexCharts so it is split into its own chunk and only
 * downloaded on pages that actually render a chart.
 */
window.loadApexCharts = () => {
    apexChartsPromise ??= import('apexcharts').then((module) => module.default);

    return apexChartsPromise;
};

let driverPromise = null;

/**
 * Lazily load Driver.js and its styles, which only the new-user tour needs.
 */
window.loadDriver = () => {
    driverPromise ??= Promise.all([import('driver.js'), import('driver.js/dist/driver.css')]).then(([module]) => module);

    return driverPromise;
};

import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';
