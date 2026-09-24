<?php

/**
 * @defgroup plugins_generic_reviewerFollowUp Reviewer Invitation & Review Follow-Up
 */

/**
 * @file index.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @ingroup plugins_generic_reviewerFollowUp
 * @brief Wrapper for the Reviewer Invitation & Review Follow-Up plugin.
 */

require_once('ReviewerFollowUpPlugin.inc.php');

return new ReviewerFollowUpPlugin();
