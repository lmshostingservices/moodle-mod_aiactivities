# AI Learning Activities (mod_aiactivities)

Turns pasted learning content into a sequence of interactive revision activities that students
work through on a phone, tablet or desktop.

Twenty-one activity types are generated: single answer, multiple answer, image cards, true or false,
multiple true or false, matching, category sort, ordering, fill the gap, drag words into gaps, select the
words, dropdown gaps, hotspot, label the diagram, slider, scenario branching, risk matrix, swipe cards, odd
one out, spot the mistake and Flashcards. Learners work through them in the LMS Labs player (the player
scormquiz.app packages use), with a lesson menu on the left. Optional scenario mode wraps every activity
in a workplace context, and optional AI narration reads each activity aloud.

The player is bundled in `player/` (see `thirdpartylibs.xml`). The question writer runs on the LMS Labs
service (`lms-labs.com`), which keeps its own copy of the quiz engine. Its source is in
`lmshostingservices/scormquiz-app` (`player/`); rebuild it with
`node scripts/build-moodle-player.mjs --out <this plugin>/player`.

## Requirements

* Moodle 4.4 or later (supported through 5.3, MySQL/MariaDB and PostgreSQL). Tested on 4.5, 5.2 and 5.3.
* PHP 8.1 or later.
* An account with the AI Grader generation service, which supplies a site ID and API key.

## What this plugin sends to an external service

Activity generation is not performed on your Moodle server. When a teacher generates activities,
this plugin sends the following to the generation service configured in the plugin settings
(`https://lms-labs.com` by default):

* the learning content the teacher pasted into the form;
* the chosen language, and the number of activities requested;
* the optional scenario settings (country, industry, sector, worker level, job roles);
* the optional narration settings (whether narration is wanted, and which voice);
* the site ID and API key that identify the subscription.

A site that writes on its own AI key (Bring your own AI) sends the learning content and the same options to
the same service to get the quiz engine's prompt, and sends the AI's answer back to have it checked. Nothing
is charged for that.

**No student data is ever sent.** Student progress is stored only in your Moodle database.
This is declared through Moodle's Privacy API, and appears in your site's data registry.

Teachers' browsers also keep the values last used in the generation form in `sessionStorage`,
so that the form is not empty when regenerating. That data never leaves the teacher's browser
and is discarded when the browser tab closes.

Generated activities, including any narration audio, are stored in your Moodle database and are
included in course backups.

## Installation

1. Install the ZIP through *Site administration ▸ Plugins ▸ Install plugins*, or unzip it into
   `mod/aiactivities` in your Moodle directory.
2. Visit *Site administration ▸ Notifications* to complete the database upgrade.
3. Go to *Site administration ▸ Plugins ▸ Activity modules ▸ AI Learning Activities* and enter
   your site ID and API key.

There are no post-installation steps beyond entering the credentials, and no Composer or build
step is required.

## Configuration

| Setting | Description |
| --- | --- |
| API URL | The base URL of the generation service. Leave at the default unless you have been given a different endpoint. |
| Site ID | The identifier issued with your subscription. |
| API key | The secret issued with your subscription. Stored write-only. |
| Teacher checks AI activities before learners see them | On by default. A newly generated set stays hidden from learners until a teacher ticks that they have checked it and releases it. Who released it, and when, is recorded. |
| Tell learners about AI | On by default. Learners see a short "Made with AI" notice naming the teacher who checked the set, with an "About AI here" explanation. |
| Pause AI generation | Off by default. Stops all AI generation and narration on the site at once; released activities keep working. |

If the optional `local_aiconfig` plugin (AI Grader Central Config) is installed, it holds the
site ID and API key centrally for every AI Grader plugin and takes priority over the values
stored here. `local_aiconfig` is optional: this plugin works without it.

## Responsible AI and the EU AI Act

AI Learning Activities uses AI to write practice activities (and optional narration) from content a
teacher provides. It does not mark learners with AI or make decisions about them: answers are
checked against the answer key the teacher released. Our classification and the features that
support transparency and human oversight are set out in [docs/eu-ai-act.md](docs/eu-ai-act.md).
In short:

* **Check before release** (on by default): new sets wait for a teacher, who confirms they have
  checked every question and answer before learners see them.
* **Learner notice and machine-readable marker**: learners are told the activities were made with AI
  and who checked them; the page carries a schema.org JSON-LD marker with the IPTC
  `trainedAlgorithmicMedia` digital source type and `data-ai-generated` attributes (Article 50).
* **Pause switch** for administrators, **"Using AI responsibly"** guidance for teachers (Article 4),
  and Moodle log events for generation, release and removal of activities.

This is the provider's technical analysis, not legal advice.

## Credits

Generation consumes credits from your subscription: 2 credits per activity, or 3 per activity
when narration is enabled. The current balance is shown at the top of the activity page for
users who can generate content.

## Capabilities

| Capability | Purpose | Default roles |
| --- | --- | --- |
| `mod/aiactivities:addinstance` | Add the activity to a course | Editing teacher, Manager |
| `mod/aiactivities:view` | View and complete the activities | Student, Teacher, Editing teacher, Manager |
| `mod/aiactivities:create` | Generate, edit and regenerate activity content | Editing teacher, Manager |

## Completion

The activity provides one custom completion rule, *Student must complete all activities
correctly*. Students have unlimited attempts; completion is recorded once every activity in the
set has been answered correctly.

## Privacy

Student attempt data (progress, completion state and score) is stored in the
`aiactivities_attempts` table and is exported and deleted through Moodle's Privacy API. Course
reset can delete all attempts for a course.

## Accessibility

All activity types can be completed with a keyboard as well as with a mouse or touch. Results
are announced through a live region, narration can be stopped, and animations are suppressed
when the browser requests reduced motion.

## Support and issues

Please report bugs and feature requests on the issue tracker listed on the plugin's Moodle
Marketplace page.

## Licence

GNU GPL v3 or later. See `LICENSE`.
