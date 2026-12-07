<?php

declare(strict_types=1);
page_header(t('page_not_found'));
echo '<section class="card"><p>'.h(t('page_not_found_message')).'</p><a class="btn primary" href="'.h(app_url('dashboard')).'">'.h(t('dashboard')).'</a></section>';
page_footer();
