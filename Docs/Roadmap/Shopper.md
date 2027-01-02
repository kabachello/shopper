This file describes an app for watching offers for products and organizing the best-buy opportunities using Ai agents and the ExFace no-code platform for business web apps. 

The idea is, that the user can describe some product to find (a car, a TV, insurance, anything), a list of shops (websites) to watch and let the AI monitor and analyse offers, notifying the user of best opportunities, explaining the pros and contras. The app shall primarily save time watching and comparing offers of different formats and possibly even for different product models (e.g. multiple car models with similar characteristics). 

The app allows to track detailed information about product models (alternatives) and offers, ultimately helping the user to choose the best fit for budget. 

## Use cases

### Used cars

- describe a car to find (project)
- Monitor kleinanzeigen.de, mobile.de and possibly other websites using predefined search queries
- save offers in a comparable format in local Watchlist 
- analyze each offer via AI and rank it according to the objectives
	- keep a list of car models identified by hsn/tsn with and assign one to each offer If possible
		- save model properties on model level (e.g. Fuel consumption, hp, etc.)
		- rank models according to user feedback
	- fill out a structured list of properties of interest for every model: cruise control, android auto, etc. 

Since this first use case is focused on Germany, use German for all the master data, custom attribute aliases, etc. 
### Insurance

### Electronics

## Data model

### Project

The objective is what we need to buy: a car, a TV, a bicilce, etc. Here we describe desired properties, price level, etc. 

- user_uid - in future we will support multiple users with separate projects
- name
- description - important part of agent instruction! This is where the user describes, what he wants. 
- language

#### Project requirements

Generic attribute definitions for offers. Each project has its own set of properties.

Users should define requirements for most important things they want to see in every offer and add weights to define criticality, e.g.:

- Bluetooth (`== 1` critical)
- Age (`< 10`, high)
Each requirement becomes a custom attribute of an offer, backed by an assessment row.

Table `project_requirement`:

- project_id
- name
- name_short - abbreviation of the generated attribute (e.g. for narrow column headers). The name is used if empty.
- description
- alias - custom attribute alias, resolved through the requirement assessment lookup
- group - display group in the requirements tables, separate from attribute groups
- data_type - alias of the type model (see definition behavior)
- condition - desired condition assessed by AI, e.g. `== 1`, `= black`, `> 4,6`; use weight 0 to exclude a requirement from ranking
- weight - to indicate the importance of a requirement: `0` not ranked (informational only - e.g. HSN/TSN), `1` low ... `4` critical. 
- sorter - int to order the attributes when used in `~CUSTOM` attribute group. Use `OrderingBehavior` to populate this attribute automatcially.
- attribute_groups - comma separated list of group aliases. 
- model_property (bool) - set true to create a product model property from this requirement. 

Some requirements can be marked as model properties. This will make them get stored on model level too. This allows to rank models too and also allows to copy these values from the model if an offer does not explicitly contain them, but a model can be determined. 

The requirements object uses `CustomAttributeDefinitionBehavior`. Offers use
`CustomAttributesLookupBehavior` to expose assessment values as custom attributes,
including reading, filtering and sorting. The lookup overrides the definition's
`data_address` with an empty value, so aliases are not treated as physical offer
columns. Product models continue using `CustomAttributesJsonBehavior` for their
shared model properties.

Separate lookup configurations handle numeric and text requirements. Both the
definition filters and value-sheet filters must use matching type selections:
numbers use the calculated numeric value for comparisons, while text keeps its
original value. Stored canonical decimals are restored without localized-text
parsing during re-enrichment.

Example requirements for cars:

- offer and model
	- hsn - not ranked
	- tsn - not ranked
	- ps - must be > 120
	- motor_l - not ranked
	- kraftstoff 
	- verbrauch_autobahn <7
	- verbrauch_innerorts <8
	- verbrauch_kombiniert
- offer only
	- android auto must be true
	- schiebedach - not ranked
	- 2_zonen_klima

#### Project criteria

Rating criteria for this project. Criteria are evaluated per offer. The score is percentage - from 0 to 100. 

Criteria a weighted. Some are more important then others. 

The weighted average of all criteria results in `score_criteria`, one component
of the offer's total score.

Deleting a criterion also deletes its dependent offer scores. Custom score
lookups exclude legacy scores whose criterion no longer exists.

- project_id
- name
- description
- weight
- sorter - Use `OrderingBehavior` to populate this attribute automatcially.

Create custom attributes from criteria score using `CustomAttributesLookupBehavior`. 

#### Offer source

Offer sources like search URLs in web shops or market places. 

- project_id
- shop_id
- name, description
- prototype_path
- uxon_config - save everything needed for the prototype here: search url, possible configuration, etc. 

### Offer source prototypes

Sources for offers can be very different: emails on an imap/pop3 server, rss feeds, websites to be scraped. 

For maximum flexibility, we will use PHP prototype classes to query different sources, normalize data and save offers. 

#### Prototypes or Workflows? 

Using separate prototypes is probably the quickest way to start. In future, we could also use configurable Workflows to read the list of adds, read the contents for each add and map that to the internal model. 



### Master data

#### Product category

List of different product categories: car, TV, etc. Edit a category in Products to set
`offer_enrichment_instructions`: Markdown guidance for relevance, requirement extraction
and model identity. Empty instructions use the generic enrichment rules.

The enrichment agent references the named `category_offer_enrichment` concept in its
instructions and configuration. It uses the existing `DataPrintoutConcept` to load only
the current project's category, using `~input:product_category` from the project context
passed by the ETL step. Projects without a category load no category guidance.

For example, a car category can define generation separately from the canonical
`model_revision` values `pre-facelift` and `facelift 2021`. Ask for visible evidence
(headlights, grille, bumpers, rear lights, dashboard) and an explanation of uncertainty.
Registration year supports identification but does not prove a revision. Modified or
replacement parts and conflicting photos must not become guessed revisions. Put these
rules in category instructions, not in the generic agent. This guidance does not itself
attach images; image transport is a separate concern.

#### Shop

Shops to monitor. Possible place for shop-specific configs like a link to a data source, which would be required for shops with authentication. 

### Product model

Model knowledge base. Either predifined or automatically generated model descriptions: concrete car models, TV models. 

While agents do deeper research, they will collect knowledge about each model here. 

We can also collect user opinion on each model and rate it in turms of suitability. 

- project_id
- model_number - manufacturer/category identifier, potentially shared by revisions; optional
- model_name - e.g. `5008`
- model_revision - category-defined design or hardware revision, e.g. `facelift 2021`;
  empty means unknown or not applicable, never implicitly pre-facelift
- model_suffix - e.g. `EAT8 1.6 BlueHDI`
- product_category_id
- manufacturer_id - e.g. id of `Peugeot`
- manufactured_from_year
- manufactured_to_year
- properties_json
- `LABEL` - concat manufacturer name, model name, revision and technical suffix
- AI analysis fields
	- summary - user-oriented explanation of what makes up this model
	- verdict - good choice if what?
	- relevance - very low (-2), low, medium (0), high, very high (2)
	- riscs
	- notes - agents should store their knowledge about the model here

Enrichment returns and persists `model_revision` separately from the technical suffix.
Different revisions do not merge, even with the same model number or an explicit known
model ID. A known revision does not match an unknown one. Existing models keep an empty
revision until identified; no revision is inferred from old production-year ranges.

#### Web research and shared knowledge

The offer enrichment, offer analysis and offer chat agents use the installed
`exface.UrlDataConnector.WebSearch` skill (`web_search` and `web_browse`).
The skill's owning app must be installed; Shopper exports the skill assignments,
not a copy of the external skill.

Offer analysis researches gaps in reliability, typical failures, maintenance and
recalls for the exact model, revision and technical variant. Its existing
`product_model` response updates the shared summary, risks and notes, preserving
useful knowledge and adding source links, applicability and research dates.
Project-specific suitability stays in verdict and relevance. Individual defects
and seller claims must not become general model facts.

Enrichment reads the current project's model knowledge through the
`product_model_knowledge` concept. It reuses applicable facts for identification
and model-property requirements, and researches unresolved specifications when
needed. Optional equipment and individual condition still need offer-specific
evidence. Chat consults the assigned model's knowledge and can research follow-up
questions, but does not write model notes or scores; persistent research updates
are handled by offer analysis.

Agents prefer authoritative sources, distinguish model risks from confirmed
defects, and report unsuccessful research explicitly. Web queries contain only
public product identity and technical terms, never private project information,
seller details or user feedback.

Example properties:

- Cars (properties in German)
	- hsn - not ranked
	- tsn - not ranked
	- ps - must be
	- motor_l - not ranked
	- kraftstoff 
	- verbrauch_autobahn
	- verbrauch_innerorts
	- verbrauch_kombiniert

### Manufacturer

- name, description

### Offer

The offer is a universal storage for buying opportunities.

Multiple shops/platforms may list the same offer, so we need this mapping table: e.g. mobile.de will often be listed on Kleinanzeigen too. 

Offer sources are mirrored into shop offers add the combined into a unified offer with maximum information from all sources. The offer is the base for further evaluation. 

- project_id
- name, description
- product_model_id
- seller_name
- seller_address
- city - city where the offer is located
- price
- status
- requirements_json - retained only for migration recovery; no longer written
- analysis attributes filled by AI
	- summary 
	- riscs
- score_requirements - weighted requirement fulfilment
- score_criteria - weighted average of `offer_score` (formerly `score_avg`)
- score_total - `(score_requirements + 2 * score_criteria) / 3`; default descending sort
- feedback - what the user likes/dislikes. This can be used by agents to further improve their analysis

Requirement weights are low 1, medium 2, high 3 and critical 4. Unranked
requirements have no score or fulfilment indicator and are excluded completely,
including from the 25% fallback. Unknown fulfilment of ranked requirements
remains NULL in storage and counts as 25% for ranking. Any critical requirement assessed at 0% forces
`score_requirements` to 0%. If an entire score component is unavailable, the total
uses the available component; if both are unavailable, the total is NULL.

#### Offer requirement assessment

Table `offer_requirement_score` stores one row per offer and project requirement:

- offer_id
- project_requirement_id
- value - typed custom attribute value stored as text
- score - percentage from 0 to 100, including partial fulfilment; NULL if unknown
- comment - important AI side notes, especially for incomplete fulfilment
- feedback - mandatory explanation for a manual override

The offer editor shows every requirement in a separate Requirements tab, grouped
by `project_requirement__group`, with fulfilment and manual-override indicators.
The Override action requires feedback and preserves the user's assessment during
subsequent enrichment. A score is required only for ranked requirements. Saving
refreshes the score summary separately, preserving unsaved offer edits.
AI enrichment cannot erase an existing known assessment
with an unknown response. New offers and requirements initialize missing
assessment rows automatically.

The migration preserves existing values without inventing fulfilment scores.
Existing offers receive those scores on their next AI enrichment.

#### Offer images

Save image URLs for all offers.

- offer_id
- image_url

Not quite clear, how to deduplicate them in case of multiple sources? Maybe just use the first source? 

#### Shop offer

Local extract of important information from a real shop ad. 

- shop_id
- project_id
- offer_source_id
- created_by_flow_run_uid - UID of the flow run that created this shop offer
- modified_by_flow_run_uid - UID of the flow run that last updated this shop offer
- ad_no - local identifier of the ad in the concrete shop. Not necessarily unique! If the ad changes substantially, we will create a new shop offer with the same id
- url
- price
- seller_name
- seller_address
- title
- description - original text from the shop as-is
- metadata_json - if the source provides metadata (product properties), put it here as-is
- status
	- 10 imported 
	- 20 offer update failed
	- 30 offer updated
	- 60 requirements analysed
	- 70 analysis failed
	- 100 processed
- offer_id

#### Offer score

A percentual score for every criteria. 

- creteria_id
- offer_id
- score
- feedback - user feedback to this particular criteria. 

#### Offer AI conversations

Remembering conversations per offer allows to continue asking the Ai about the offer any time. 

A conversation may affect multiple offers! The technical conversation happening when analysing the offer should be stored here too. 

Table `offer_conversations`:

- offer_id
- ai_conversation_id

### Offer message

In the message table we will save all communication with shops and sellers. 

## Offer ETL

The process to read the different offer sources and transform into structured consistent offers is a multi-step data flow. 

Each step should read the results of previous steps from the DB, so that each step can be re-run separately. 

Each step shall produce notes, that give users and insight on what was done. In particularly, each error must be logged as a separate note in addition to a regular log entry.

#### Manual shop offer creation

Not all shops will allow easy automatic imports, so there is always a fallback to manually creating shop offers and copy-pasting the contents from a regular browser.

**Manual shop offers MUST be processed and analyzed by the agents exactly like imported ones.** They only skip the sourcing (extract) step and enter the ETL flow at the same point as scraped shop offers:

- a manual shop offer is saved with status `10 imported` and `offer_source_id = NULL`, so the following steps (`OfferConstruction`, `OfferAiEnrichment`, `OfferAiAnalysis`) pick it up like any other unprocessed shop offer.
- the project is set directly on the shop offer (`project_id`) because there is no offer source to derive it from.
- the user only needs to provide the URL and paste the ad text into `description`. Everything else (price, seller, requirements, product model) may be left empty and will be extracted by the agents from the pasted text.
- `ad_no` should be derived from the URL automatically if possible (e.g. `?id=453765159` for mobile.de), so that deduplication works for manual shop offers too.
- since there is no structured metadata, `metadata_json` remains empty and agents MUST rely on `description`. Make sure, `description` can hold long texts.
- none of the ETL steps may require an offer source or source-specific metadata to process a shop offer.

### Sourcing (extract)

The flow starts with an extract step from `kabachello.Shopper.offer_source` to `kabachello.Shopper.shop_offer` based on the prototype `OfferSourcing`. This prototype will go through all offer sources of all projects, instantiate and run their prototypes. It will produce un-processed shop offers. 

The goal is to monitor saved searches and to fill local snapshots (shop offers) in a consistent way, so that further steps will not need to care about shop differences. 

#### Scrapers

Use website-specific scrapers to monitor save search queries on web shops and market places. 

The user should save search URLs in offer sources, then a data flow step will instantiate the offer source prototypes for each source and make them contact the search endpoints, parse the results and update the shop offers: insert new ones and change state of existing ones. 

The scrapers will then visit each offer page and fetch details and images. These will be mapped to shop offer requirements, images and description.

##### MobileDeSearch

**Postponed** - use manual shop offer creation for mobile.de ads, that are not mirrored to Kleinanzeigen. 

Tests (12.2026) showed, that mobile.de blocks all non-browser clients (HTTP 403 "Zugriff verweigert"): plain PHP/Guzzle, Python `curl_cffi` with browser impersonation and headless Chrome. Only a visible (non-headless) Chrome controlled via DevTools protocol (e.g. `dmore/chrome-mink-driver` from `axenox/bdt`) could read search results and details. This requires a desktop session, so it is not suitable for unattended server-side imports.

- https://github.com/neuleo/mobile-de-mcp/ 
	- sources copied to `/3rdParty/mobile-de-mcp-main` - remove after implementation!
##### KleinanzeigenDeSearch

- https://github.com/elRicharde/KleinanzeigenScraper
	- sources copied to `/3rdParty/KleinanzeigenScraper-main` - remove after implementation

#### Email monitors

We could enable email notifications to a special mailbox and query that via ImapConnector. We would still need to scrape details URLs, but would not need to use website search forms. 

#### Deduplication

We need to quickly find out, if we already processed that shop ad. Before saving the shop offer we need to check, if one already exists with the same combination of project, shop and `ad_no`. If so, we need to check, if OT changed (that is probably source specific as we will need to compare title, description and probably som of the metadata). 

- if it is a new `ad_no` - create a new shop offer- if there are differences with an existing shop offer with the same `ad_no` - create a new shop offer for the same offer as the old one. 

This way, shop offers will not only show, where the offer came from, but also how these sources changed over time. Source prototypes need to implements a compare-algorithm because they know the data their source provides and should know, what to compare. Ideally this should even detect re-upped ads to Kleinanzeigen, etc. 

We probably can't use any of the generic attributes as a static behavior cannot know them.

#### Notes

Create a success note for every offer source processed. Include the numbers or read, created and updated shop offers. 

### Offer enrichment (transform)

The second flow step is a transform-step from `shop_offer` to `offer` via `OfferConstruction` prototype. This step will read all shop offers in state `< offer updated` and create/update corresponding offers. 
We will process shop offers one-by-one with a combination of programmed logic and AI

1. If `offer_id === NULL`, look for an existing offer
	1. If found - use it
	2. If not - create an empty one
2. Merge global fields like title, price, seller data

To find existing offers for new shop offers compare:

- seller address (if known) or seller name (only if address is not known because names can differ per shop)
- title

We should also track offer status:

- 10 active - at least one shop offer, which is not obsolete
- 20 irrelevant - AI analysis showed, that this offer does not fit our project at all (not all source will provide relevant offers only - e.g. Kleinanzeigen cannot filter cars by number of seats). 
- 50 analysed  - `active` + AI analysis ran
- 80 rejected - `active`, but rejected sorted away by user. 
- 100 - obsolete - all shop offers offline

### Check requirements (transform)

The next step from `shop_offer` to `offer` will use and AI agent to

1. detect, if the offer is relevant
2. fill requirements from ad description and metadata. 
3. Find the product model or create a new one

The corresponding ETL prototype will be `OfferAiEnrichment`. It will handle shop offers with `offer updated <= state < requirements analysed`

Exclude `irrelevant` offers from further processing (e.g. criteria analysis). They still need to remain in the system to properly import source data and to re-process them over and over again. 

#### Model assignment

The AI agent must also assign a product model if possible: 

- look for an existing one matching the offer context
- create a new one if the offer has sufficient information.

If the offer fits an existing product model, but does not have enough information for all requirements,  model properties can be used to enrich the offer. 

The tracking/enrichment agent can probably use a lower level LLM, than the analysis agent later. 

Model assignment could be a separate step too, but that would result in a separate agent and a separate conversation, while it can probably be simply part of the the result of the requirements analysis. We will start without a separate ETL step.

### Offer analysis (load)

When the offer is completely constructed, another AI agent shall Analyse the combined offer with all shop offers, history, etc. and 

- fill the analysis fields of the offer
- read/update product model knowledge
- create/update criteria scores

The step goes from `offer` to `offer_score` and uses the `OfferAiAnalysis` prototype. It shall make the agent fill out a JSON schema. With all the criteria and analysis result. 

## Tracking communication with sellers

Table `offer_message`:

- offer_id
- sent_on
- direction - in, out
- channel - email, in-app
- subject
- body
- status - draft, sent. SQL attribute checking if `sent_on` is set. 

We will use the draft status to let AI propose a message to send. The user will copy-paste it to where ever he is to send it through and mark it then as sent. 

## User interface

Main menu

- Shopper - main page
	- 
	- Master data
		- Products - split page with categories and models
		- Shops 

### Main page

page shows a split with offer table on the left and a top-bottom split with projects and product models on the right (~30%). Right tables filter the offer table. 

Offer table:

- columns
	- image
	- price
	- score
	- attribute group `list_attributes`
- optional columns
	- all custom attributes (group)

### Offer editor

Tabbed editor with Ai chat as left sidebar. Tabs:

- Offer
	- helpful header with score indicator
	- widget group for offer attributes
	- widget group for requirements 
- Shops (shop offers)
- AI conversations

### Project editor

Tabbed editor. Tabs:

- project 
- requirements
- criteria
- sources
## App structure

kabachello/shopper

- Common
	- OfferSources - classes need for offer sources to work go here
		- AbstractOfferSource.php
- ETLPrototypes
	- OfferAiEnrichment.php
	- OfferAiAnalysis.php
	- OfferConstruction.php
	- OfferSourcing.php
- OfferSources - real source prototypes go here
	- MobileDeScraper.php
	- KleinanzeigenDeScraper.php

## Future improvements

### Offers snapshot

History of changes for offers. Only create a record here for changes on the offer. This could probably be implemented simply using the [[JournalingBehavior]]. 

- date
- offer_id
- price
- description

### Filter custom attribute columns

We could hide custom attribute columns from tables, when filtering over `project` - leaving only columns of attributes of this particular project. We could generate a `hidden_if` for each column and would need to implement support for `hidden_if` on columns in `DataTable`. 
