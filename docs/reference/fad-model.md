# UAMSWP Find-a-Doc, Data Model Reference

Source-derived reference generated September 20, 2026 from UAMS-Web/UAMSWP-Find-a-Doc (v2.3.0). Paths are relative to that repository. Line numbers were accurate at generation time; re-verify against the current checkout before relying on one.

Repo: `UAMSWP-Find-a-Doc`, plugin v2.3.0 (`uamswp-find-a-doc.php:7`). Bootstrap loads all `includes/class.fad-*.php` on `plugins_loaded` (`includes/find-a-doc.php:10-23`). Everything under `includes/_unused/` (Meta Box + old ACF PHP definitions) is **not loaded**, ignore it.

---

## 1. Custom Post Types

All registered in `includes/class.fad-custom-post.php` on `init` priority 0. All are `public`, `show_ui`, `has_archive`, `publicly_queryable`, `show_in_rest = true`, `rest_controller_class = WP_REST_Posts_Controller`, `menu_position 30`. None set `capability_type` except `expertise`; all set an explicit `capabilities` map.

| CPT slug | Line | Labels (name/singular) | rewrite | supports | hierarchical | rest_base | capabilities |
|---|---|---|---|---|---|---|---|
| `provider` | `:71` | Providers / Provider | none (`'slug' => 'provider'` is passed at top level, **not** inside `rewrite`, so the effective rewrite slug is the post type name `provider`) | title, author, thumbnail, revisions | false | `provider` | `edit_physician`, `read_physician`, `delete_physician`, `edit_physicians`, `edit_others_physicians`, `publish_physicians`, `read_private_physicians`, `read`, `delete_physicians`, `delete_private_physicians`, `delete_published_physicians`, `delete_others_physicians`, `edit_private_physicians`, `edit_published_physicians` (`:31-46`) |
| `location` | `:143` | Locations / Location | default | title, author, thumbnail, revisions, page-attributes | **true** | `location` | `*_location` / `*_locations` set (`:105-120`) |
| `expertise` | `:219` | Areas of Expertise / Area of Expertise | `rewrite = ['slug'=>'expertise','with_front'=>true,'pages'=>true,'feeds'=>true]` (`:188-193`) | title, editor, thumbnail, excerpt, page-attributes, revisions | **true** | `expertise` | `capability_type => 'page'` plus `edit_expertise`, `read_expertise`, `delete_expertise`, `edit_expertises`, `edit_others_expertises`, `publish_expertises`, `read_private_expertises` (`:179-187`, `:201`) |
| `condition` | `:293` | Conditions / Condition | default | title, editor, author, thumbnail, revisions, custom-fields | false | `condition` | `*_condition(s)` set (`:255-270`) |
| `treatment` | `:367` | Treatments and Procedures / Treatment and Procedure | default | title, editor, author, thumbnail, revisions, custom-fields | false | `treatment` | `*_treatment(s)` set (`:329-344`) |
| `clinical-resource` | `:441` | Clinical Resources / Clinical Resource | default | title, author, revisions, custom-fields (**no editor, no thumbnail**) | false | `clinical_resource` | `*_clinical_resource(s)` set (`:403-418`) |

Declared `taxonomies` arg: provider → `department, patient_type, treatment, medical_term, condition`; location & expertise → `treatment, condition`; others → empty. (Several of those, e.g. `department`/`medical_term`/`specialty`, are **not registered**, their registrations are commented out.)

Provider "Featured image" labels are renamed to "Headshot" via `post_type_labels_provider` (`:3217-3228`).

---

## 2. Taxonomies

All in `includes/class.fad-custom-post.php`, on `init` priority 0, all `public => true`, `show_ui => true`, `show_admin_column => false`, **`meta_box_cb => false`** (no default term metabox, terms are set through ACF taxonomy fields). Additionally all `[slug]div` metaboxes are force-removed on `admin_menu` (`:3044-3148`).

| Taxonomy | register line | Post types | hierarchical | rewrite slug / with_front | show_in_rest | rest_base |
|---|---|---|---|---|---|---|
| `condition` | `:654` | provider | false | `condition` / true | true | `condition` |
| `treatment` | `:717` | provider | false | `treatment` / true | true | `treatment` |
| `service_line` | `:906` | location, provider | true | `service-line` / true | true | `service_line` |
| `degree` | `:976` | provider | false | `degree` / true | true | `medical_degree` |
| `patient_type` | `:1046` | location, provider | true | `patient_type` / true | true | `patient_type` |
| `clinical_title` (label "Clinical Specialization") | `:1114` | provider | true | `clinical_title` / true | true | `clinical_title` |
| `clinical_admin_title` | `:1186` | provider | true | `clinical_admin_title` / true | true | `clinical_admin_title` |
| `affiliation` (Hospital Affiliations) | `:1261` | provider | false | `affiliation` / true | true | `affiliation` |
| `institute_affiliation` | `:1319` | provider | false | `institute_affiliation` / true | true | `institute_affiliation` |
| `language` | `:1383` | location, provider | false | `language` / true | true | `language` |
| `academic_position` | `:1516` | provider | true | `academic-position` / true | **not set** |, |
| `academic_college` | `:1589` | provider | true | `college` / true | not set |, |
| `school` | `:1651` | provider | false | `school` / false | not set |, |
| `residency_year` | `:1713` | provider | false | `residency_year` / false | not set |, |
| `academic_department` | `:1773` | provider | true | `academic_department` / false | not set |, |
| `board` (Specialty/Subspecialty Certificate) | `:1831` | provider | false | `board` / false | not set |, |
| `certifying_body` | `:1889` | provider | false | `certifying_body` / false | not set |, |
| `association` | `:1947` | provider | false | `association` / false | not set |, |
| `educationtype` | `:2023` | provider | false | `educationtype` / false | not set |, |
| `portal` | `:2097` | location, provider | false | `portal` / true | true | `portal` |
| `academic_title` (Faculty Title) | `:2173` | provider | true | `academic_title` / true | true | `academic_title` |
| `academic_admin_title` | `:2260` | provider | true | `academic_admin_title` / true | true | `academic_admin_title` |
| `recognition` | `:2331` | provider | false | `recognition` / false | not set |, |
| `region` | `:2403` | location | true | `region` / false | not set |, |
| `location_type` | `:2482` | location | true | `location_type` / false | not set |, |
| `gmb_cat_provider` | `:2544` | provider | true | `gmb_cat_provider` / false | not set |, |
| `gmb_cat_location` | `:2606` | location | true | `gmb_cat_location` / false | not set |, |
| `building` (Facility) | `:2678` | location | true | `building` / false | not set |, |
| `parking` | `:2740` | location | false | `parking` / false | not set |, |
| `brand_organization_uams` | `:2815` | location, provider | true | `brand_organization_uams` / false | not set |, |
| `brand_organization` (third-party) | `:2898` | location, provider | true | `brand_organization` / false | not set |, |

Note: inside each `$rewrite` array there is also a `hierarchical` key that often differs from the top-level `hierarchical` arg (e.g. `condition` rewrite says `true`, taxonomy is `false`). The top-level one governs term structure.

**Commented out / not registered** (present but disabled): `specialty` (`:780`), `department` (`:843`), `medical_term` (`:1445`). ACF fields still reference `specialty` and `medical_term` (`physician_medical_specialties`, `physician_medical_terms`, `location_medical_specialties`, `location_medical_terms`, `expertise_medical_terms`), those fields point at non-existent taxonomies and are in "Deprecated" tabs.

---

## 3. ACF Field Groups

**Where:** ACF PRO **local JSON**, loaded via `acf/settings/load_json` from `assets/json/acf-json/` (`includes/class.fad-acf-functions.php:45-61`). 58 group JSON files. Two groups are additionally defined in PHP with `acf_add_local_field_group()` in `includes/class.fad-acf-blocks.php:49+` (the block groups). No Meta Box usage in the loaded code (Meta Box requirement is commented out in `required-plugins.php:82-84`; `includes/_unused/class.fad-*-mb.php` are dead files).

**ACF Custom Database Tables** is in play: `ACFCDT_JSON_DIR` → `assets/json/acf-tables` and `acfcdt/settings/store_acf_values_in_core_meta` is `__return_false` (`class.fad-acf-functions.php:16-26`). Tables `uamswp_physicians` (post_type `provider`) and `uamswp_locations` (post_type `location`) map a subset of fields to custom columns, those fields are **not in `wp_postmeta`**. A programmatic writer must use `update_field()`, not `update_post_meta()`.

Group → location summary:

| Group key | File | Attached to |
|---|---|---|
| `group_uamswp_physicians` | `group_uamswp_physicians.json` | post_type == provider |
| `group_uamswp_locations` | `group_uamswp_locations.json` | post_type == location |
| `group_uamswp_expertise`, `group_expertise_page_options` | … | post_type == expertise |
| `group_conditions_cpt` | … | post_type == condition |
| `group_treatments_cpt` | … | post_type == treatment |
| `group_clinical_resources` | … | post_type == clinical-resource |
| `group_page_region_filter` | … | post_type == page |
| `group_uamswp_schema`, `group_uamswp_header_*` | … | **no location rules** (clone-source libraries only) |
| taxonomy groups | see §3.7 | taxonomy == … |
| options groups | see §5 | options_page == … |

### 3.1 Providers, `group_uamswp_physicians` (post_type == provider), complete

Tabs omitted; `*` = required. Type in brackets; `→` = target.

**Details tab**
- `physician_first_name` [text] **required** (`field_physician_first_name`)
- `physician_middle_name` [text]
- `physician_last_name` [text] **required**
- `physician_pedigree` [select], allow_null, choices: `Jr., Sr., II, III, IV, V, VI, VII, VIII, IX, X`
- `physician_degree` [taxonomy → `degree`], multiple, return id
- `physician_gender` [radio] **required**, allow_null, choices: `female=Female, male=Male, other=Other`
- `physician_searchable` [true_false], default 1
- `physician_full_name` [text], auto-generated on save
- `physician_medium_name` [text]
- `physician_languages` [taxonomy → `language`] **required**, default `["English"]`

**Brand:** `physician_brandorg` [clone of `field_schema_brandorg_multiple`]

**Portrait:** `_thumbnail_id` [image, key `field_physician_featured_image`], `physician_image_wide` [image]

**Media:** `physician_youtube_link` [url], `physician_podcast_name` [text]

**Clinical**
- `physician_resident` [true_false]
- `physician_eligible_appointments` [button_group] **required**, `0=No, 1=Yes`
- `physician_primary_care` [button_group] **required**, `0=No, 1=Yes`
- `physician_accepting_patients` [button_group] **required**, `0=No, 1=Yes`
- `physician_referral_required` [button_group] **required**, `0=No, 1=Yes`
- `physician_second_opinion` [button_group] **required**, `0=No, 1=Yes`
- `physician_appointment_link` [url], default `https://uamshealth.com/appointments`
- `physician_title` [taxonomy → `clinical_title`] **required**, allow_null
- `physician_service_line` [taxonomy → `service_line`] **required**, allow_null
- `physician_npi` [number] **required**
- `physician_pid` [number] **required**
- `physician_patient_types` [taxonomy → `patient_type`] **required**
- `physician_clinical_bio` [wysiwyg]
- `physician_short_clinical_bio` [textarea]
- `physician_clinical_focus` [wysiwyg]
- `physician_medical_specialties` [taxonomy → `specialty`] (taxonomy not registered)
- `physician_portal` [taxonomy → `portal`] **required**
- `physician_hidden` [true_false]
- `physician_asp_filter` [text], auto-generated on save

**Resident profile**, group `physician_resident_profile_group`:
`physician_resident_hometown_international` [true_false]; `physician_resident_hometown_city` [text]*; `physician_resident_hometown_state` [select]* (all 50 states + D.C., Guam, Puerto Rico, Northern Mariana Islands, Virgin Islands, value = full name except `"D.C." => "District of Columbia"`); `physician_resident_hometown_country` [text]*; `physician_resident_school` [taxonomy → `school`]*; `physician_resident_academic_department` [taxonomy → `academic_department`]*; `physician_resident_academic_chief` [true_false]; `physician_resident_academic_year` [taxonomy → `residency_year`]*

**Academic**
- `physician_academic_title` [text]
- `physician_academic_appointment` [repeater] → `academic_title` [text], `academic_title_tax` [taxonomy → `academic_title`]*, `department` [taxonomy → `academic_department`]* (key `field_5d4099f605575`)
- `physician_academic_admin_title` [repeater] → `academic_admin_title_tax` [taxonomy → `academic_admin_title`]*, `department` [taxonomy → `academic_department`]*
- `physician_academic_bio` [wysiwyg]

**Research**
- `physician_research_bio` [wysiwyg], `physician_research_interests` [textarea], `physician_research_profiles_link` [url] (key `field_physician_profiles_link`), `physician_pubmed_author_id` [text] (key `field_pubmed_author_id`), `physician_author_number` [select] choices `1,3,5,9`
- `physician_select_publications` [repeater] → `pubmed_id_pmid` [text]*, `pubmed_id_lookup` [acfe_button], `pubmed_information` [textarea]

**Education**
- `physician_education` [repeater] → `education_type` [taxonomy → `educationtype`]*, `school` [taxonomy → `school`]*, `description` [text]
- `physician_boards` [taxonomy → `board`]
- `physician_associations` [taxonomy → `association`]

**Location:** `physician_locations` [relationship → `location`] **required**; `physician_affiliation` [taxonomy → `affiliation`] **required**; `physician_region` [taxonomy → `region`] (auto-set on save)

**Expertise:** `physician_expertise` [relationship → `expertise`]

**Conditions/Treatments:** `physician_conditions_cpt` [post_object → `condition`, multiple]; `physician_treatments_cpt` [post_object → `treatment`, multiple]; `physician_medical_terms` [taxonomy → `medical_term`] (unregistered tax)

**Clinical resources:** `physician_clinical_resources` [relationship → `clinical-resource`]

**Recognition:** `physician_recognitions` [taxonomy → `recognition`, multiple]; `physician_awards` [repeater] → `year`, `title`, `information` [text]

**Google My Business**
- `physician_schema_gmb_query` [button_group] `0=No,1=Yes`
- `physician_schema_google_cid` [clone of `field_schema_google_cid_multiple`] **required**
- `physician_gmb_exclude` [button_group] **required** `0=No,1=Yes`
- `physician_gmb_cat` [taxonomy → `gmb_cat_provider`] **required**

**Schema:** `physician_alternatename` [clone `field_schema_alternatename`]; `physician_sameas` [clone `field_schema_sameas`]

**Extra:** `physician_additional_info` [wysiwyg]

**Deprecated tab:** `physician_prefix` [select] (`Dr., Mr., Mrs., Ms.`); `physician_academic_short_bio` [text]; `physician_academic_office` [text]; `physician_academic_map` [select] (~40 UAMS building choices keyed 116–155); `physician_contact_information` [repeater] → `type` [select: `phone, fax, mobile, email, sms`], `information` [text]; `physician_clinical_admin_title` [repeater] → `clinical_admin_title_tax` [taxonomy → `clinical_admin_title`]*, `physician_clinical_admin_area` [taxonomy → `service_line`]*; `physician_institute_affiliation` [taxonomy → `institute_affiliation`]; `physician_academic_college` [taxonomy → `academic_college`]; `physician_academic_position` [taxonomy → `academic_position`]

### 3.2 Locations, `group_uamswp_locations` (post_type == location), complete

**Parent/identity:** `location_parent` [button_group]* `0=No,1=Yes`; `location_parent_id` [post_object → `location`]* (query limited to top-level published, `class.fad-acf-functions.php:1517`); `location_type` [taxonomy → `location_type`]; `location_portal` [taxonomy → `portal`]*; `location_prepend_the` [button_group]* `0/1`; `location_hidden` [button_group]* `0/1`; `location_service_line` [taxonomy → `service_line`]

**Brand:** `location_brandorg_query` [clone `field_schema_brandorg_query`]*; `location_brandorg` [clone `field_schema_brandorg`]*; `location_ac_query` [button_group]* `0/1`

**Address:** `location_address_1` [text]*; `location_building_query` [button_group]* `0/1`; `location_building` [taxonomy → `building`]*; `location_building_floor` [select]* (24 options: `""`=Select, `0`=Single-Story/Is the Building, `B`, `G`, `1`…); `location_suite` [text]*; `location_city` [text]*; `location_state` [select]* (51 US state abbreviations, default `AR`); `location_zip` [maskfield]*; `location_map` [google_map]*; `location_region` [taxonomy → `region`]*

**Directions:** `location_parking_map` [google_map]; `location_parking` [wysiwyg]; `location_direction` [wysiwyg]

**Details:** `location_about` [wysiwyg]; `location_short_desc` [textarea]; `location_youtube_link` [url]; `location_affiliation` [wysiwyg]; `location_prescription_query` [button_group]* `0/1`; `location_prescription_type` [radio] default `pharm`, `pharm`/`clinic`/`custom`; `location_current_prescription_clinic` + `location_current_prescription_pharm` [acfe_dynamic_message]; `location_prescription` [wysiwyg]*

**Appointment info:** `location_appointments_query` [button_group]* `0/1`; `location_appointment`, `location_appointment_bring`, `location_appointment_expect` [wysiwyg]

**Contact:** `location_phone` [maskfield]*; `location_ac_appointments_query` [button_group]* `0/1`; `location_ac_appointments_primary` [maskfield]*; `location_ac_appointments_specialty` [maskfield]*; `location_clinic_phone_query` [button_group]* `0/1`; `location_new_appointments_phone` [maskfield]*; `location_appointment_phone_query` [button_group]* `0/1`; `location_return_appointments_phone` [maskfield]*; `location_fax` [maskfield]; `location_phone_numbers` [repeater] → `location_appointments_text` [text]*, `location_appointments_phone` [maskfield]*, `location_appointments_additional_text` [text]

**Photos:** `location_image_override_parent` [button_group]* `0/1`; `location_image_override_parent_featured` [button_group]* `0/1`; `_thumbnail_id` [image, key `field_location_featured_image`]; `location_image_override_parent_wayfinding` [button_group]* `0/1`; `location_wayfinding_photo` [image]; `location_image_override_parent_gallery` [button_group]* `0/1`; `location_photo_gallery` [gallery]

**Hours**, group `location_hours_group`:
- `location_hours_variable` [button_group]* `0/1`; `location_hours_variable_info` [wysiwyg]*; `location_24_7` [button_group]* `0/1`
- `location_hours` [repeater] → `day` [select]* (Sunday…Saturday), `closed` [button_group]* `0=Open,1=Closed`, `open` [time_picker]* `g:i a`, `close` [time_picker]*, `comment` [text]
- `location_after_hours` [wysiwyg] (key `field_after_hours`)
- `location_modified_hours` [button_group]* `0/1`; `location_modified_hours_reason` [wysiwyg]*; `location_modified_hours_start_date` [date_picker]* `F j, Y`; `location_modified_hours_end` [button_group]* `0/1`; `location_modified_hours_end_date` [date_picker]*
- `location_modified_hours_group` [repeater] → `location_modified_hours_title` [text], `location_modified_hours_information` [wysiwyg], `location_modified_hours_24_7` [button_group]* `0/1`, `location_modified_hours_times` [repeater] → `location_modified_hours_day` [select]*, `_closed` [button_group]* `0=Open,1=Closed`, `_open`/`_close` [time_picker]*, `_comment` [text]
- `location_holiday_hours` [repeater] → `date` [date_picker]*, `label` [text]*, `closed` [button_group]* `0=Open,1=Closed`, `open`/`close` [time_picker]*
- `location_telemed_query` [button_group]* `0/1`; `location_telemed_patients` [radio]*, `all=New and Existing Patients, existing=Existing Patients Only, new=New Patients Only`; `location_telemed_24_7` [button_group]* `0/1`; `location_telemed_hours` [repeater] → `day`*, `closed`*, `open`*, `close`*, `comment`
- `location_telemed_modified_hours_query` [button_group]* `0/1`; `location_telemed_modified_hours_reason` [wysiwyg]*; `_start_date`*, `_end` [button_group]*, `_end_date`*, `_24_7` [button_group]*; `location_telemed_modified_hours_times` [repeater] → `_day` [select]*, `_closed` [button_group]* `0=Available,1=Unavailable`, `_open`*, `_close`*, `_comment`

**Relationships:** `physician_locations` [relationship → `provider`, key `field_location_physicians`]; `location_expertise` [relationship → `expertise`]; `location_conditions_cpt` [post_object → `condition`, multiple]; `location_treatments_cpt` [post_object → `treatment`, multiple]; `location_clinical_resources` [relationship → `clinical-resource`]

**MyChart scheduling** (tab hidden unless `mychart_scheduling_query_system` option is on): `location_scheduling_query` [true_false]; `location_scheduling_title_general` [text]; `location_scheduling_intro_general` [textarea]; `location_scheduling_options` [repeater]* → `location_scheduling_title` [text]*, `location_scheduling_intro` [textarea], `location_scheduling_item_title_nested` [text]*, `location_scheduling_item_intro_nested` [textarea], `location_scheduling_vt` [text]*, `location_scheduling_ser` [text], `location_scheduling_dep` [text], `location_scheduling_fallback` [wysiwyg]

**External website:** `location_url` [link, return array]; `location_web_name` [text]*

**Alert:** `location_current_alert` [acfe_dynamic_message]; `location_alert_modification` [radio]* default `nothing`, `nothing, suppress, override, prepend, append`; `location_alert_heading` [text]; `location_alert_body` [wysiwyg]; `location_alert_color` [select], `inherit, alert-success, alert-danger, alert-warning, alert-info`

**Closing:** `location_closing` [true_false]; `location_closing_date` [date_picker]*; `location_closing_length` [button_group]* `temporary/permanent`; `location_reopen_known` [button_group]* `tbd/date`; `location_reopen_date` [date_picker]*; `location_closing_info` [wysiwyg]; `location_closing_telemed` [button_group]* `0/1`

**Google My Business:** `location_schema_gmb_query` [button_group] `0/1`; `location_schema_google_cid` [clone `field_schema_google_cid`]*; `location_gmb_exclude` [button_group]* `0/1`; `location_gmb_prefix` [button_group]* `0/1` default 1; `location_gmb_cat` [taxonomy → `gmb_cat_location`]*; then ten GMB attribute flags, all [button_group]* with choices `notapplicable=Not Applicable, 0=No, 1=Yes` (return **label**): `has_wheelchair_accessible_elevator`, `has_wheelchair_accessible_entrance`, `has_wheelchair_accessible_restroom`, `has_restroom`, `requires_appointments`, `requires_temperature_check_customers`, `requires_masks_customers`, `requires_temperature_check_staff`, `requires_masks_staff`, `is_sanitizing_between_customers`

**Schema/IDs:** `location_schema_localbusiness` [clone `field_schema_localbusiness_single`]; `location_npi_query` [button_group] `0/1`; `location_npi` [repeater]* → `location_npi_item` [number]*; `location_va_station_id` [text]*; `location_hospital_aha_id`*, `location_hospital_aha_name`*, `location_hospital_ccn_id`*, `location_hospital_ccn_name`* [text]; `location_schema_additionalType`, `location_schema_medicalspecialty`, `location_schema_alternatename`, `location_schema_sameas` [clones]

**Deprecated:** `location_address_2`, `location_abbreviation`, `location_description` [text]; `location_email` [maskfield]; `location_medical_specialties` [taxonomy → `specialty`]; `location_medical_terms` [taxonomy → `medical_term`]; `location_clinic`, `location_facility`, `location_alert_suppress` [true_false]

### 3.3 Areas of Expertise, `group_uamswp_expertise`
`post_excerpt` [textarea]*; `_thumbnail_id` [image]*; `expertise_cta` [repeater → `cta_bar_heading`*, `cta_bar_body`*, `cta_bar_action_type`* (`url/phone/none`), `cta_bar_button_text`*, `cta_bar_button_url`*, `cta_bar_button_description`*, `cta_bar_phone_prepend`*, `cta_bar_phone`*]; `expertise_brandorg` [clone]; `expertise_alternate_names` [repeater → `text`]; `expertise_youtube_link`; `expertise_podcast_name`; `physician_expertise` [relationship → provider, key `field_expertise_physicians`]; `expertise_providers_fpage_intro`, `expertise_providers_fpage_short_desc_query`, `expertise_providers_fpage_short_desc`, `expertise_providers_fpage_featured_image`; `location_expertise` [relationship → location, key `field_expertise_locations`]; `expertise_locations_fpage_intro`, `_short_desc_query`, `_short_desc`, `_featured_image`; `expertise_region` [taxonomy → region]; `expertise_descendant_fpage_intro`, `_short_desc_query`, `_short_desc`, `_featured_image`; `expertise_associated` [relationship → expertise, self-excluded]; `expertise_associated_fpage_intro`, `_short_desc_query`, `_short_desc`, `_featured_image`; `expertise_clinical_resources` [relationship → clinical-resource]; `expertise_clinical_resources_fpage_intro`, `_short_desc_query`, `_short_desc`, `_featured_image`; `expertise_condition_treatment_fpage_intro`; `expertise_conditions_cpt` [post_object → condition]; `expertise_conditions_fpage_intro`; `expertise_treatments_cpt` [post_object → treatment]; `expertise_treatments_fpage_intro`; `expertise_schema_medicalspecialty`, `expertise_schema_code_nucc`, `expertise_schema_medicalcode`, `expertise_schema_sameas`, `expertise_schema_medicinesystem` [clones]; `expertise_medical_terms` [taxonomy].
Second group `group_expertise_page_options`: `hide_sub_areas_of_expertise`, `hide_from_sub_menu` [true_false].

### 3.4 Conditions, `group_conditions_cpt`
`condition_searchable` [button_group `0/1`]; `condition_alternate` [repeater → `text`]; `medline_code_type` [button_group: `none`, `icd`=ICD-10-CM, `ndc`=NDC Drug Codes, `lonic`=LONIC lab tests]; `medline_code_id` [text]*; `condition_embed_codes`; `condition_youtube_link`; `condition_short_desc`; `condition_cta` [repeater, same 8 CTA sub-fields]; `condition_clinical_trials` [true_false]; `condition_podcast_name`; `condition_schema_subtype`, `condition_schema_infectiousagent`, `condition_schema_infectiousagentclass` [clones]; `condition_schema_primaryprevention`, `condition_schema_secondaryprevention`, `condition_schema_possibletreatment`, `condition_schema_typicaltest` [relationship → treatment]; `condition_schema_code`, `condition_schema_sameas`, `condition_schema_additionalType` [clones]; `condition_treatments` [→treatment]; `condition_expertise` [→expertise]; `condition_locations` [→location]; `condition_physicians` [→provider]; `condition_clinical_resources` [→clinical-resource]; `condition_content` [wysiwyg].

### 3.5 Treatments, `group_treatments_cpt`
`treatment_procedure_searchable`; `treatment_procedure_alternate` [repeater → `text`]; `medline_code_type`; `medline_code_id`*; `treatment_procedure_embed_codes`; `_youtube_link`; `_short_desc`; `treatment_procedure_cta` [repeater, same CTA sub-fields]; `_clinical_trials`; `_podcast_name`; schema clones: `_schema_medicalentity_subtype`, `_schema_medicaltest_subtype`, `_schema_medicalprocedure_subtype`, `_schema_therapeuticprocedure_subtype`, `_schema_medicaltherapy_subtype`, `_schema_additionalType`, `_schema_imagingtechnique`, `_schema_subtest`, `_schema_tissuesample`, `_schema_usesdevice`, `_schema_proceduretype`, `_schema_drug`, `_schema_duplicatetherapy`, `_schema_code`, `_schema_relevantspecialty`, `_schema_sameas`; relationships → condition: `_schema_primaryprevention`, `_schema_secondaryprevention`, `_schema_treatedmedicalcondition`, `_schema_usedtodiagnose`, `treatment_conditions`; `treatment_procedure_expertise`, `_locations`, `_physicians`, `_clinical_resources`; `treatment_procedure_content` [wysiwyg].

### 3.6 Clinical Resources, `group_clinical_resources`
`clinical_resource_title_short`; `clinical_resource_excerpt` [textarea]; `_thumbnail_id` [image]; `clinical_resource_image_square`; `clinical_resource_asp_filter` [acfe_hidden]; **`clinical_resource_type` [radio]\***, `text=Article, infographic=Infographic, video=Video, doc=Document, provider_spotlight=Provider Spotlight`; `clinical_resource_syndicated`* `0/1`; `clinical_resource_text_nci_query`* `0/1`; `clinical_resource_nci_embed`*; `clinical_resource_syndication_url`*; `clinical_resource_text`*; `clinical_resource_infographic`*, `_descr`*, `_transcript`*; `clinical_resource_video`*, `_descr`*, `_transcript`*; `clinical_resource_document_descr`*; `clinical_resource_document` [repeater]* → `document_title`*, `document_file`*; `clinical_resource_spotlight_provider` [post_object → provider]*; `clinical_resource_spotlight_qa` [repeater]* → `spotlight_qa_question`*, `spotlight_qa_answer`*; `clinical_resource_spotlight_image_wide`; `clinical_resource_spotlight_phone`; `clinical_resource_providers`, `_locations`, `_aoe`, `_conditions`, `_treatments`, `_related` [relationships]. (Requiredness is conditional on `clinical_resource_type`.)

### 3.7 Taxonomy-term field groups
- `association` → `association_url`* (clone), `association_sameas`, `association_alternatename`
- `brand_organization` + `brand_organization_uams` → `group_brandorg`: `brandorg_name`*, `brandorg_legalname`, `brandorg_alternatename`, `brandorg_organization_subtype`*, `brandorg_educationalorganization_subtype`*, `brandorg_additionaltype`, `brandorg_description`, `brandorg_disambiguatingdescription`, `brandorg_slogan`, `brandorg_logo`, `brandorg_image`, `brandorg_contactpoint_postaladdress` [repeater: `_contacttype`*, `_streetaddress_query`*, `_streetaddress`*, `_postofficeboxnumber`*, `_addresslocality`*, `_addressregion`*, `_postalcode`*, `_addresscountry`*], `brandorg_contactpoint_telephone` [repeater: `_contacttype`*, `_text`*, `_contactoption`*], `brandorg_contactpoint_faxnumber` [repeater: `_contacttype`*, `_text`*], `brandorg_contactpoint_email` [repeater: `_contacttype`*, `_text`*], `brandorg_url`, `brandorg_mainentityofpage`, … (full list `assets/json/acf-json/group_uamswp_brand_organization.json`)
- `building` → `group_uamswp_facility`: `facility_name`*, `facility_alternatename`, `facility_place_subtype`*, `facility_place_subtype_building`*, `facility_place_subtype_complex`*, `facility_additionaltype`, `facility_sameas`, `facility_google_cid_query`*, `facility_google_cid`*, `facility_brandorg_query`*, `facility_brandorg`*, `facility_streetaddress`*, `facility_city`*, `facility_state`*, `facility_zip`*, `facility_region`* [→region], `facility_map`*, `facility_parking`* [→parking], `facility_photo`, `facility_globallocationnumber`
- `board` → `certificate_name`*, `certificate_certifying_body`* [→certifying_body], `certificate_type`*, `certificate_primary_specialty_query`*, `certificate_primary_specialty_options`*, `certificate_primary_specialty_certifying_body`*, `certificate_primary_specialty_certificate`* [→board], `certificate_url_query`*, `certificate_url`*, `certificate_alternatename`, `certificate_sameas`
- `certifying_body` → `certifying_body_url_query`*, `certifying_body_url`*, `certifying_body_alternatename`, `certifying_body_sameas`
- `clinical_title` → `group_uamswp_clinical_specialization` (NUCC taxonomy code set), ~48 fields, all named `clinical_specialization_*`: `…_extension_query`*, `_extension_national_query`*, `_extension_unique_query`*, `_extension_org_query`*, `_extension_provider_type`*, `_extension_authority`*, `_extension_certificate`* [→board], `_extension_training_type`*, `_extension_training_distinct_query`*, `_extension_training_level`*, `_extension_training_specialty`*, `_extension_training_subspecialty`*, `_extension_training_url`*, `_extension_training_accreditation_query`*, `_extension_training_accreditation_org`*, `_extension_training_accreditation_org_url`*, `_extension_accrediting_authority_query`*, `_extension_examination_query`*, `_code_query`*, `_code`*, `clinical_specialty_name`*, `_name_display`*, `_valid`*, `_definition_query`*, `_definition`*, `_definition_source_query`*, `_definition_source`*, `_title`*, `_title_alt`, `_name_patient_query`*, `_name_patient`*, `_name_patient_alt`, `_cms_code_inherit_query`*, `_cms_code_query`*, `_cms_code`*, `_cms_code_type`*, `_medicalspecialty_member_inherit_query`*, `_medicalspecialty_member`*, `_onetsoc_code_inherit_query`*, `_onetsoc_code_query`*, `_onetsoc_code`*, `_onetsoc_code_name`*, `_isco08_code_inherit_query`*, `_isco08_code_query`*, `_isco08_code`*, `_sameas_occupation_inherit_query`*, `_sameas_occupation`*, `_sameas_field_inherit_query`*, `_sameas_field`*
- `academic_college` → `college_url`
- `degree` → `degree_name`*, `degree_ctdl`* [select], `degree_alternatename`, `degree_sameas`
- `affiliation` → `affiliation_location`* [relationship → location]
- `language` → `language_name_native_query`*, `language_name_native`*, `language_bcp47`*, `language_schema_sameas`
- `parking` → `parking_name`*, `parking_alternatename`, `parking_place_subtype`*, `parking_additionaltype`, `parking_sameas`, `parking_google_cid_query`*, `parking_google_cid`*, `parking_streetaddress`*, `parking_city`*, `parking_state`*, `parking_zip`*, `parking_region`*, `parking_map`*, `parking_instructions`*, `parking_photo`, `parking_globallocationnumber`
- `portal` → `portal_url` [link], `portal_content` [wysiwyg]

### 3.8 Clone-source library, `group_uamswp_schema` (no location rules)
`schema_medicalspecialty_single`, `schema_medicalspecialty_multiple`, `schema_sameas` [repeater → `schema_sameas_url`*], `schema_additionalType` [→ `schema_additionalType_uri`*], `schema_alternatename` [→ `schema_alternatename_text`*], `schema_url`, `schema_medicalcode` [→ `_codingsystem`*, `_codevalue`*, `_name`*, `_url`], `schema_medicalentity_subtype`, `schema_medicalentity_subtype_availableservice`, `schema_medicaltest_subtype`, `schema_medicalprocedure_subtype`, `schema_therapeuticprocedure_subtype`, `schema_medicaltherapy_subtype`, `schema_medicalimagingtechnique`, `schema_medicaltest`, `schema_tissuesample`, `schema_medicalcondition`, `schema_medicaldevice`, `schema_medicalproceduretype`, `schema_drugprescriptionstatus`, `schema_drug`, `schema_medicaltherapy`, `schema_medicalcondition_subtype`, `schema_infectiousagent`, `schema_infectiousagentclass`, `schema_nucc_single`, `schema_nucc_multiple`, `schema_medicinesystem`, `schema_localbusiness_single`, `schema_google_cid`, `schema_google_cid_multiple`, `schema_brandorg_query`, `schema_brandorg`, `schema_brandorg_multiple`, `schema_nonprofitstatus`, `schema_globallocationnumber`.
Also `group_uamswp_header_graphic` (`page_header_graphic` group), `group_uamswp_header_hero` (`page_header_hero` repeater), `group_uamswp_header_landingpage` (`page_header_landingpage` group), no location rules.

---

## 4. Roles, capabilities, save hooks, validation, generated titles/slugs, sync, cron

### Roles / caps
- `add_roles_on_plugin_activation()` runs on **`init` priority 0** (not activation), `class.fad-custom-post.php:2906-2963`. Adds `doc_editor` ("Doc Profile Editor") and `doc_admin` ("Doc Profile Admin"). Both can edit providers and locations but **cannot publish** (`publish_physicians`/`publish_locations` false) and cannot delete published.
- `add_theme_caps()` on `admin_init` (`:2978-3040`) grants administrator ~50 caps, including both hyphen and underscore variants for clinical resources.

### save hooks (all `includes/class.fad-acf-functions.php`)
| Priority | Hook/function | Effect |
|---|---|---|
| 5 | `physician_save_post` (`:207`) | Mutates `$_POST['acf']` **before** ACF writes: builds `field_physician_full_name` as `First [Middle] Last[&nbsp;Pedigree][, Degrees]`; builds `field_physician_asp_filter` from expertise+condition+treatment titles; copies `location_region` from each related location into `field_physician_region`; copies first related location's `location_portal` into `field_physician_portal`. **Provider region and portal are derived, do not set them directly.** |
| 5 | `uamswp_sync_acf_save_post` (`:933`) | Bidirectional relationship sync (see §7) |
| 5 | `clinical_title_save_post` (`:779`) | `clinical_title` term fields inherit from parent term when the `*_inherit_query` flags are on |
| 5 | `uamswp_spotlight_reconcile_providers` (`:2193`) | Merges featured provider into `clinical_resource_providers` |
| 5 | `uamswp_spotlight_reconcile_ontology` (`:2837`), `uamswp_spotlight_capture_ontology_providers` (`:2939`) | Spotlight ontology mirroring |
| 6 | `resources_save_post` (`:441`) | Builds `field_clinical_resource_asp_filter` from related provider/location/expertise/condition/treatment/resource titles |
| 7 | `location_save_post` (`:657`) | Cross-fills featured ⇄ wayfinding image; if `location_parent` + `location_parent_id` set, copies parent's `location_region` |
| 10 (default) | `update_facetwp_index` (`:185`) | Re-indexes the post in FacetWP |
| 20 | `location_save_post_after` (`:728`) | Sets `post_parent` = `location_parent_id` (or 0) via `wp_update_post`, **location hierarchy is derived from the ACF field, not set directly** |
| 20 | `uamswp_spotlight_sync_title` (`:2319`), `uamswp_spotlight_save` (`:2469`), `uamswp_spotlight_provider_guard` (`:2585`) | See below |
| 50 | `custom_excerpt_acf` (`:1113`) | Sets `post_excerpt` from `physician_short_clinical_bio` / `location_short_desc` / `post_excerpt` / `clinical_resource_excerpt`, with fallbacks `physician_clinical_bio` / `location_about` stripped and truncated to 160 chars |
|, | `transition_post_status` → `uamswp_spotlight_status_sync` (`:2656`); delete → `uamswp_spotlight_delete_sync` (`:2715`) | Release provider link when a spotlight leaves publication |

### Auto-generated titles / slugs
- **Only clinical resources of type `provider_spotlight`**: `uamswp_spotlight_sync_title` (`:2321-2428`) sets `post_title = 'Get to Know ' . <provider full name>` on every save, and derives `post_name = sanitize_title('Get to Know ' . <medium name w/o prefix>)` **once**, then freezes it with post meta `_uamswp_spotlight_slug_locked` set at publish/future/private. `uamswp_spotlight_save` (`:2471`) also sets the featured image (override → provider wide portrait → headshot) and regenerates `clinical_resource_excerpt` from the provider.
- Providers/locations/etc. have **no** auto title, `post_title` is authored, and `physician_full_name` is only an ACF field. Provider name helpers live in `class.fad-helper-functions.php:420` (`uamswp_provider_names()` returning `full, medium, medium_no_prefix, short, short_possessive, sort, …`).

### Validation (server-side, ACF `acf/validate_value`)
- Image aspect-ratio setting + validation for every image field (`:1558`, `:1625`).
- Spotlight-specific: `uamswp_spotlight_validate_excerpt` (`:1939`), `…_validate_featured_image` (`:1966`), `…_validate_provider` (`:2004`, provider must resolve an image), `…_validate_qa` (`:2054`, minimum Q&A rows). Default questions seeded on auto-draft (`:2096`).

### Field defaults applied at load/prepare
- Portal defaults to term slug `uams-mychart` (`:74-97`) for both provider and location.
- Language defaults to term slug `english` (`:107`).
- Location region defaults to term slug `central` (`:135`).

### External sync / cron
- **Press Ganey** (`class.fad-functions.php:286-455`): custom cron schedule `every_two_hours` (`:252`), scheduled on `init` in admin only as `uamswp_provider_pg_sync_hook` (`:342-352`), handler `sync_provider_pg_data()` (`:356`) loops **all published providers**, reads `physician_npi`, calls `https://api1.consumerism.pressganey.com/api/bsr/comments?personId=<NPI>&perPage=10&days=540&additionalFields=reviewSummary`, stores response in post meta **`_syndicated_api_data`**. Token cached in transient `pg_api_token` (hard-coded appId/appSecret at `:394`). Retry/429 backoff in `fetch_pg_api_with_retry()`.
- **FacetWP cron** (`class.fad-fwp-functions.php:496-511`): hourly `fwp_indexer` event runs a full re-index; plus per-post index on every ACF save.
- **PubMed** (`class.fad-functions.php:101-228`): `eutils.ncbi.nlm.nih.gov` esummary lookup feeding `physician_select_publications`, plus shortcode `[pubmed terms="…" count="10"]`.
- **MedlinePlus** (`class.fad-functions.php:817-920`): `get_medline_api_data($code,$type)` / `display_medline_api_data()` hitting `https://connect.medlineplus.gov/service?` driven by condition/treatment `medline_code_type` + `medline_code_id`; cached in a transient `medline-api-<type>-<code>`. Admin JS `admin/js/acf-medline.js`.
- **MyChart open scheduling** (`class.fad-functions.php:1607-1633`): iframe built from options `mychart_scheduling_domain`, `mychart_scheduling_instance`, `mychart_scheduling_linksource` + per-location `location_scheduling_vt/ser/dep`.
- **NRC Health** sync exists but is fully commented out (`class.fad-functions.php:262-281`).
- **Doximity / GMB / MyChart** are **export-only** CSV generators (§5), not inbound sync.

### Sessions
`includes/class.fad-set-session.php` does `session_start()` and writes arbitrary `$_SESSION[$variable]` from `$_REQUEST`, but it is **not included** by `find-a-doc.php`, so it is dead code. No other session use.

---

## 5. Settings pages and stored options

`includes/class.fad-settings-pages.php` registers one ACF options page + 7 sub-pages (capability `edit_posts`):
`fad-settings` (Find-a-Doc Settings), `uamswp-fad-providers`, `uamswp-fad-locations`, `uamswp-fad-expertise`, `uamswp-fad-resources`, `uamswp-fad-tax`, `uamswp-fad-mychart`, `uamswp-fad-remove-ontology`. `my_acf_google_key()` (`:78-93`) pushes option `fad_google_key` into ACF's `google_api_key` setting on `acf/init`.

Options stored (ACF option fields, prefix `options_`):
- **fad-settings** (`group_uams_fad_settings`): `fad_google_key`*, `fad_jump_links_title`, `fad_default_brandorg_clinical`, `fad_default_brandorg_affiliation`, `fad_default_brandorg_credit`, `fad_default_brandorg_locationcreated`, `fad_default_brandorg_copyright` (choices populated from `brand_organization_uams` terms, `class.fad-acf-functions.php:1789-1825`)
- **Providers**: `provider_archive_headline`, `provider_archive_featured_image`*; `provider_single_name`, `provider_plural_name`; `provider_mainline`; plus ~34 `provider_fpage_*` label fields
- **Locations**: `location_archive_headline`, `location_archive_featured_image`*; `location_single_name`/`_plural_name`; `location_descendant_single_name`/`_plural_name`; `location_alert_heading_system`, `location_alert_body_system`, `location_alert_color_system`; `location_prescription_clinic_system`, `location_prescription_pharm_system`; `location_telemed_descr_system`; `location_afterhours_descr_system`; ~46 `location_fpage_*` / `location_descendant_fpage_*` labels
- **Expertise**: `expertise_descendant_single_name`/`_plural_name`, `expertise_single_name`/`_plural_name`, archive page fields, ~52 `expertise_fpage_*` labels
- **Resources**: `clinical_resource_type_single_name`/`_plural_name`, `clinical_resource_single_name`/`_plural_name`, archive page fields, ~55 `clinical_resource_fpage_*` labels
- **Conditions & Treatments (`uamswp-fad-tax`)**: `conditions_archive_headline`, `conditions_archive_intro_text`, `conditions_single_name`/`_plural_name`; `treatments_archive_headline`, `treatments_archive_intro_text`, `treatments_single_name`/`_plural_name`; `condition_treatment_single_name`/`_plural_name`; `conditions_fpage_*`, `treatments_fpage_*`, `condition_treatment_fpage_*` (each with `_general/_provider/_location/_expertise/_clinical_resource` title+intro variants); legacy `group_fad_taxonomy` duplicates the archive headline/intro fields
- **MyChart**: `mychart_scheduling_query_system`, `mychart_scheduling_domain`*, `mychart_scheduling_instance`*, `mychart_scheduling_linksource`
- **Remove Medical Ontology**: `remove_ontology_criteria` [repeater → `remove_service_lines` (→service_line), `remove_regions` (→region)]

**Non-ACF option:** `ajax_search_pro_id`, registered into core General Settings by `UAMSPhysicians_Settings` (`includes/class.fad-settings.php:29-38`).

**GMB / CSV export page**, `includes/class.fad-gmb-settings-page.php`: submenu `uamswp-gmb-export` under `fad-settings`, capability `manage_options` (`:7-10`). It stores nothing; it generates four nonce-protected CSVs on `admin_init`: `download_doximity_csv` → `doximity_csv_export()` (`:61`, U.S. News/Doximity upload template), `download_gmb_provider_csv` → `gmb_provider_csv_export()` (`:335`, one GMB profile per provider × location, UTM-tagged), `download_gmb_location_csv` → `gmb_location_csv_export()` (`:1111`), `download_mychart_csv` → `mychart_csv_export()` (`:1873`, provider profile URLs for Epic/MyChart).

---

## 6. ACF blocks

**`includes/class.fad-acf-blocks.php`**, `acf_register_block_type` on `acf/init` (`:9-47`):

| Block name | Title | Render template | Field group (defined by `acf_add_local_field_group` in the same file) |
|---|---|---|---|
| `acf/fad-locations` | UAMS Find-a-Doc Locations | `templates/blocks/locations.php` | `group_block_fad_locations` (`:51`): `block_fad_locations_heading`, `_description`, `_filter_type`, `_filter_aoe`, `_filter_region`, `_filter_ids`, `_background_color`, `_more`, `_more_text`, `_more_button_text`, `_more_button_url`, `_more_button_description` |
| `acf/fad-providers` | UAMS Find-a-Doc Providers | `templates/blocks/providers.php` | `group_block_fad_providers` (`:414`): `block_fad_providers_heading`, `_description`, `_filter_aoe`, `_filter_location`, `_filter_region`, `_filter_ids`, `_count`, `_background_color`, `_more`, `_more_text`, `_more_button_text`, `_more_button_url`, `_more_button_description` |
| `acf/fad-recognitions` | Provider Recognition List | `templates/blocks/recognitions.php` | `group_block_fad_recognitions` (`:879`): `select_recognition_list` |

**`includes/class.fad-acf-functions.php:1226-1281`** registers two more via render callbacks:

| Block name | Title | Callback | Field group (JSON) |
|---|---|---|---|
| `acf/uamswp_fad_facetwp_cards` | FacetWP Cards | `fad_facetwp_cards_callback` (`:1292`) | `group_facetwp_cards`, `facetwp_heading`*, `facetwp_template_name`*, `facetwp_background_color`* |
| `acf/uamswp_fad_facetwp_blocks` | FacetWP Block | `fad_facetwp_blocks_callback` (`:1355`) | `group_facetwp_blocks`, `facetwp_block_heading`*, `_hide_heading`, `_pre_template_facets` [repeater: `facet_name`*, `alignment`], `_facet_template`, `_post_template_facets` [repeater: `facet_name`, `alignment`], `_include_pager`, `_background_color` |

(The JSON group location rules use `block == acf/uamswp-fad-facetwp-blocks` / `-cards`, i.e. hyphenated, while registration uses underscores, a known mismatch worth verifying in a live install.)

Other blocks in `templates/blocks/` without registration here: `appointment.php`, `appointment-provider.php`, `clinical-resources.php`, `clinical-trials.php`, `locations-phone.php`.

---

## 7. Relationship graph

Field name (key) per edge. Pairs marked **↔** are kept in sync by `uamswp_sync_acf_save_post` + `bidirectional_acf_update()` (`class.fad-acf-functions.php:933-1107`), note the **shared field name** on both sides is what makes the sync work.

| Edge | Provider side | Location / other side | Auto-synced? |
|---|---|---|---|
| Provider ↔ Location | `physician_locations` (`field_physician_locations`) | `physician_locations` (`field_location_physicians`) | **Yes** (`:944-970`) |
| Provider ↔ Expertise | `physician_expertise` (`field_physician_expertise`) | `physician_expertise` (`field_expertise_physicians`) | **Yes** (`:972-998`) |
| Location ↔ Expertise | `location_expertise` (`field_location_expertise`) | `location_expertise` (`field_expertise_locations`) | **Yes** (`:952-990`) |
| Expertise ↔ Expertise | `expertise_associated` (`field_expertise_associated`) | same field, self | **Yes** (`:1000-1006`); self excluded from query (`:1745`) |
| Provider → Condition | `physician_conditions_cpt` [post_object] | reverse: `condition_physicians` (`field_condition_physicians`) | **No auto-sync** |
| Provider → Treatment | `physician_treatments_cpt` | reverse: `treatment_procedure_physicians` | No |
| Provider → Clinical Resource | `physician_clinical_resources` (`field_physician_clinical_resources`) | reverse: `clinical_resource_providers` | Only for spotlights |
| Location → Condition / Treatment | `location_conditions_cpt`, `location_treatments_cpt` | reverse: `condition_locations`, `treatment_procedure_locations` | No |
| Location → Clinical Resource | `location_clinical_resources` (`field_location_clinical_resources`) | `clinical_resource_locations` | Only for spotlights |
| Expertise → Condition / Treatment | `expertise_conditions_cpt`, `expertise_treatments_cpt` | reverse: `condition_expertise`, `treatment_procedure_expertise` | No |
| Expertise → Clinical Resource | `expertise_clinical_resources` (`field_expertise_clinical_resources`) | `clinical_resource_aoe` | Only for spotlights |
| Condition ↔ Treatment | `condition_treatments` | `treatment_conditions` | No (plus schema edges `condition_schema_primaryprevention/_secondaryprevention/_possibletreatment/_typicaltest` → treatment, and `treatment_procedure_schema_primaryprevention/_secondaryprevention/_treatedmedicalcondition/_usedtodiagnose` → condition) |
| Clinical Resource → everything | `clinical_resource_providers`, `_locations`, `_aoe`, `_conditions`, `_treatments`, `_related` | reverse fields above | Spotlight logic only |
| Location → parent Location | `location_parent` + `location_parent_id` | mirrored into `post_parent` on save (`:730-767`) | derived |
| Spotlight mirror map | `uamswp_spotlight_ontology_map()` (`:2760-2770`) | `clinical_resource_locations`←`physician_locations`→`field_location_clinical_resources`; `clinical_resource_aoe`←`physician_expertise`→`field_expertise_clinical_resources`; `clinical_resource_conditions`←`physician_conditions_cpt`→`field_condition_clinical_resources`; `clinical_resource_treatments`←`physician_treatments_cpt`→`field_treatment_procedure_clinical_resources` | Overwritten from the provider on every save |

Taxonomy-carried edges: `affiliation` terms hold `affiliation_location` [relationship → location]; `building` terms hold `facility_region` and `facility_parking`; provider region/portal are copied from the first related location.

---

## 8. Docs / README

`README.md` is one line: `# UAMSWP-Find-a-Doc`. There is no other documentation. The richest in-repo prose is the block of comments above the Provider Spotlight logic (`includes/class.fad-acf-functions.php:1900-2994`), which explains hook ordering, title/slug freezing, and ontology mirroring; and the term-slug requirements documented at `class.fad-custom-post.php:2028-2038` (portal slugs `ach-mychart`, `baptist-health-mychart`, `uams-mychart`).

---

## Gotchas for a programmatic content tool

1. Write ACF values with `update_field()` (custom DB tables bypass `wp_postmeta` for mapped provider/location fields, `assets/json/acf-tables/*.json`).
2. `physician_full_name`, `physician_asp_filter`, `physician_region`, `physician_portal`, `clinical_resource_asp_filter`, `post_excerpt`, and location `post_parent` are all **derived on `acf/save_post`**, and those handlers read `$_POST['acf']`, so they do **not** run for programmatic `wp_insert_post`/`update_field` writes. Values must be computed explicitly.
3. Required-field validation is ACF-form-only; programmatic writes bypass it.
4. Bidirectional relationship sync also only fires on form save, both sides must be written manually.
5. Term slugs are load-bearing: `uams-mychart` (portal), `english` (language), `central` (region), `_none` ordering hack for portal.
6. FacetWP index must be refreshed (`FWP()->indexer->index($post_id)`) or the post will not appear in archives/facets.
7. Provider profiles are `capabilities`-gated with custom caps (`publish_physicians` etc.); an API user needs those, not just `edit_posts`.
8. Clinical resources of type `provider_spotlight` own their title and slug, do not set them.