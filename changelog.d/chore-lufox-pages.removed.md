- The *Netresearch CI* theme is removed, together with its templates and the
  Raleway and Open Sans fonts only it used; *Lufox* replaces it as the default
  theme. A job that still names the Netresearch theme renders in the Lufox theme.
  The upgrade wizard "Repurpose: move jobs from the removed Netresearch theme to
  the Lufox theme" (`nrRepurpose_themeNrToLufox`, run with
  `vendor/bin/typo3 upgrade:run nrRepurpose_themeNrToLufox`) stores the Lufox
  theme on those jobs.
