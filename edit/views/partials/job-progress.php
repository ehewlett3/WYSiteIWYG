<?php
/**
 * THM-3: the progress panel a job form fills in (same markup and styles as the
 * site import's progress). dashboard.js uses the panel inside the submitted
 * form, else the first one on the page.
 */
?>
<div class="wysite-import-progress" data-wysite-job-progress hidden>
  <div class="wysite-import-progress__bar"><span data-wysite-import-progress-bar></span></div>
  <p class="wysite-muted" data-wysite-import-progress-status>Starting…</p>
  <pre class="wysite-import-progress__log" data-wysite-import-progress-log></pre>
  <p data-wysite-job-done hidden><a class="wysite-button" href="#" data-wysite-job-continue>Continue</a></p>
</div>
