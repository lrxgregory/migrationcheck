document.addEventListener('DOMContentLoaded', function () {
  showLoadingOnSubmit();
  showGainSinceLastRun();
});

/** The page reloads during the diagnostic: tell the user it is running, ignore double clicks. */
function showLoadingOnSubmit() {
  var form = document.querySelector('[data-glmc-form]');
  if (!form) {
    return;
  }
  var loading = form.querySelector('[data-glmc-loading]');

  form.addEventListener('submit', function (event) {
    if (form.classList.contains('is-loading')) {
      event.preventDefault();
      return;
    }
    // The buttons are not disabled: the browser would leave the chosen level out of the request.
    form.classList.add('is-loading');
    loading.textContent = loading.getAttribute('data-text');
  });

  // Back button: the browser can restore the page as it was when it was left.
  window.addEventListener('pageshow', function () {
    form.classList.remove('is-loading');
    loading.textContent = '';
  });
}

/** Compares with the previous run of the same level, kept in this browser only. */
function showGainSinceLastRun() {
  var report = document.querySelector('[data-glmc-report]');
  var gain = document.querySelector('[data-glmc-gain]');
  if (!report || !gain) {
    return;
  }
  var key = 'glmigrationcheck-' + report.getAttribute('data-glmc-report');
  var current = {
    blocking: Number(report.getAttribute('data-blocking')),
    warning: Number(report.getAttribute('data-warning'))
  };

  var previous = null;
  try {
    previous = JSON.parse(localStorage.getItem(key));
    localStorage.setItem(key, JSON.stringify(current));
  } catch (error) {
    return; // storage refused by the browser: the report works without it
  }
  if (!previous) {
    return;
  }

  var fixedBlocking = previous.blocking - current.blocking;
  var fixedWarning = previous.warning - current.warning;
  // A blocking point turned into a point to check is not announced: the numbers would be confusing.
  if (fixedBlocking < 0 || fixedWarning < 0 || fixedBlocking + fixedWarning === 0) {
    return;
  }
  gain.textContent = gain.getAttribute('data-text')
    .replace('[blocking]', fixedBlocking)
    .replace('[warning]', fixedWarning);
  gain.hidden = false;
}
