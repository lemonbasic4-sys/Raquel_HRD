# Raquel Pawnshop Human Resource Management System: A PHP-Based Workforce Analytics and Performance Evaluation Platform

**Final defense presentation · Presenter’s guide**

## Slide 1 — Ano ang system?

Ang Raquel Pawnshop HRMS ay isang web application na ginagamit ng HR, department heads, executives, at employees para pamahalaan ang employee records, suriin ang performance, at subaybayan ang career decisions. Naka-link ang bawat evaluation sa employee, position, evaluation period, at mga taong may responsibilidad na mag-rate o mag-review.

**Opening spiel** — “Magandang araw po. Susundan natin ang isang employee mula sa pagpasok ng kanyang record hanggang sa performance review. Sa bawat hakbang, ipapakita namin kung sino ang may access, saan nanggaling ang resulta, at paano ito nagagamit ng HR at ng employee.”

## Slide 2 — Isang employee, limang portal

| Portal | Responsibilidad na maipapakita sa panel |
| --- | --- |
| System Admin | Gumagawa at namamahala ng HRIS at Employee Portal accounts, nagtatakda ng access, nagre-review ng password requests, at sumusubaybay sa audit at backups. |
| HR Manager | Namamahala sa roster at organizational setup, nagre-review ng PDS at pending approvals, at gumagamit ng templates, evaluation history, workforce analytics, reports, at career planning. |
| HR Supervisor | Nagrereview ng records at pending endorsements. May organization, template, evaluation, historical import, analytics, reporting, at career functions ayon sa access. |
| HR Staff | Tumutulong sa employee encoding, corrections, evaluation forms, history, at package tracking. Nakadepende sa grant at approval workflow ang sensitibong access at pagbabago. |
| Employee | Nakikita ang sariling PDS, employment record, performance, history, at requests. Kapag reporting head o executive ang naka-login, lumalabas din ang mga team review, endorsement, o approval na sakop ng kanyang assignment. |

**Demo cue** — Ipakita ang HRIS login at Employee Portal login. Magkaiba ang employee record, login account, at authority na mag-apruba. Maaaring ma-import ang profile bago gumawa si Admin ng account.

## Slide 3 — Employee masterlist at onboarding

- Maaaring magdagdag nang paisa-isa o mag-bulk import ng employee CSV. May downloadable sample, preview, at validation ng identity at Company ID. Ang matching record ay maaaring ma-update sa reimport. Ang duplicate o conflicting ID ay kailangang i-review.
- Sa masterlist, mahahanap at mabubuksan ng authorized HR user ang employee profile, assignment, employment status, at edit history. Kasama sa employment record ang hire date, employment type, at contract period kung applicable.
- Sa Personal Data Sheet o **PDS**, nakapangkat ang personal information, addresses, contacts, government IDs, family, education, eligibility, work experience, training, skills, declarations, references, at emergency contact. Maaaring magsagot ang employee sa PDS wizard at mag-submit para sa HR review.
- Sa **My Employment**, nakikita ng employee ang sariling position, branch, department, probationary milestone kung applicable, at career timeline. Sa **Help & Corrections**, matutukoy niya ang field na kailangang ipaayos at makikita ang recent reports.

**Demo cue** — Gamitin ang [department sample CSVs](misc/sample_employees_csv/). Buksan ang preview ng isang file at ituro ang Company ID, Job Title, Rank, at Department ng iisang row.

## Slide 4 — Organizational structure at reporting lines

| Feature | Tanong na sinasagot |
| --- | --- |
| Branch, Department, at Position Management | Saan naka-assign ang tao, ano ang kanyang rank, at aling positions ang kabilang sa unit? May branch CSV workflow para sa bulk setup. |
| Operation Management | Aling branches ang sakop ng isang Area Supervisor at Regional Manager? |
| Organization chart at printable organization view | Paano nakaayos ang mga unit at posisyon? Maaaring buksan ang chart para masundan ang hierarchy. |
| Evaluation Flow at Team List | Sino ang immediate head at sino ang mga miyembro ng team na sakop ng reviewer? |

**Punto sa panel** — Mahalaga ang reporting line dahil dito nakabatay kung kaninong team review dapat lumabas ang employee.

## Slide 5 — Evaluation forms at scoring

- Sa template library, maaaring gumawa, mag-view, mag-edit, at mag-archive ng forms ayon sa role at permission. May proteksiyon sa forms na nagamit na. Ang authorized heads ay may template functions din sa Employee Portal.
- Ang **Key Result Areas (KRAs)** ang sumusukat sa inaasahang resulta ng position. Ang **Core Behaviors** ang sumusukat sa asal sa trabaho. Makikita sa template ang criteria at weight allocation bago gamitin ang form.
- Halimbawa sa seeded demo form, 80% ang KRA at 20% ang behavior. Kung 3.50 ang KRA component at 3.00 ang behavior component, ang weighted result ay **(3.50 × 0.80) + (3.00 × 0.20) = 3.40 sa 4**. Gamitin ang weights na nakalagay sa mismong form na ipinapakita.

## Slide 6 — Initial at Final para sa probationary employee

1. Piliin ang probationary employee at ang form para sa tamang position at period. Ang Initial at Final ay magkahiwalay na evaluation milestones.
2. Kumpletuhin ang rating at review sa nakatalagang account. Makikita ng reviewer ang member details, criteria, scores, at comments bago magdesisyon.
3. Sa review, maaaring i-endorse o i-approve sa naaangkop na stage. Kapag ibinalik para sa revision, kailangang ilagay ang comment para malinaw kung ano ang aayusin.
4. Tingnan ang probationary evaluation history at ang status ng review. Sa demo, ipaliwanag nang hiwalay ang evaluation result at ang aktuwal na employment status na nasa employee record.

## Slide 7 — Annual evaluation para sa regular employee

1. **Cycle at readiness.** Inihahanda ng HR ang Annual cycle at tinitingnan ang coverage ng forms, positions, at participants.
2. **Self-rating.** Binubuksan ng eligible employee ang assigned form, nire-rate ang sariling performance, at kino-confirm ang submission o rating lock. May sariling completed-ratings view. Ang President/CEO ay walang self-evaluation form sa documented workflow.
3. **Department 360.** Nagrerecord ang assigned raters ng behavior ratings para sa eligible colleagues. Sa sariling peer-rating view, makikita ng rater ang ibinigay niyang scores at average. Sa confidential review, hiwa-hiwalay pa ring mababasa ang scores gamit ang anonymous Rater labels.
4. **Head review.** Nakikita ng authorized head ang team package at member detail, nasusuri ang completeness, at naipapasa ang package sa susunod na reviewer. Makikita sa tracker kung aling stage ang pending.
5. **Approval at history.** Pagkatapos ng kinakailangang approvals, makikita ang finalized result sa mga awtorisadong history at performance views. Independent ang Annual sa Quarterly. Nasa history ang dating Quarterly results, habang disabled ang bagong Quarterly templates, cycles, at submissions.

## Slide 8 — Consolidation, history, at personal feedback

| Screen | Ano ang ipapakita |
| --- | --- |
| Evaluation Consolidation | Pumili ng approved evaluation at buksan ang employee details. Per account ang consolidation grant, kaya maaaring magkaiba ang access ng dalawang taong may magkatulad na rank. |
| Pending Approvals at Pending Endorsements | Hanapin ang item ayon sa status, employee, o organizational filters. Sa manager queue may alerts para sa overdue, low score, at missing score. |
| Evaluation History | Balikan ang evaluation period, criteria, scores, at review details. May individual, HR, at team history ayon sa role at scope, pati printable evaluation. |
| Historical Import | Ipasok ang dating printed evaluations mula sa CSV. I-review ang employee match, period, named criteria, at scores bago kumpirmahin. May import history para mabalikan ang batch. |
| My Performance | Ihambing ang latest at previous finalized scores, tingnan ang trend at equivalent criteria, at basahin ang focus areas, development plan, goal tracking, at career-readiness indicator. Kasama sa trends ang applicable historical imports. |

## Slide 9 — Transfers, promotions, at career development

- **Career Movements.** Para sa transfer, maaaring mag-request ang employee at masundan ang review ng assigned approvers. May transfer approvals para sa authorized branch manager at HR review screens. Sa career history, makikita ang pinanggalingan, bagong assignment, effective date, at dahilan.
- **Succession Planning.** Para sa promotion, sinusuri ang candidate at target position kasama ang performance evidence, readiness, at endorsements. Sa CEO approval ng promotion, naa-apply ang target position sa employee record. Ang readiness indicator ay input sa pagdedesisyon ng reviewer.
- **Career Progression.** Sa employee roadmap makikita ang movement history at movement breakdown. Maaaring balikan ng HR ang naunang assignment at ng employee ang sariling career activity.
- **Development planning.** Naitatala ang career-growth feedback at development plan sa review para may mababalikang susunod na hakbang ang employee pagkatapos ng evaluation.

## Slide 10 — Workforce analytics at reports

| Tanong ng panel | Saan makikita ang sagot |
| --- | --- |
| Paano naka-distribute ang workforce? | Dashboard at organization analytics para sa headcount, branch at department distribution, employment status, hiring, separations, at non-regular personnel watchlist. |
| Ano ang profile ng workforce? | Demographics para sa age, gender by department, civil status, educational background, at birthdays. |
| Kumusta ang performance at evaluation progress? | Performance distribution, top performers, department behavior results, at evaluation lifecycle o status overview. |
| Saan may career movement? | Talent mobility at career analytics para sa movement breakdown at progression. |
| Ano ang puwedeng dalhin sa meeting? | Sa Report Generation, pumili ng **Employee Masterlist** o **Performance Summary**, mag-filter ayon sa kailangan, at mag-export sa CSV o printable PDF. Ang performance report ay gumagamit ng approved evaluations. |

**Demo cue** — Magpakita ng isang dashboard metric, pagkatapos ay buksan ang report na makapagbibigay ng detalye. Kung roster lang ang na-import, gumamit ng ibang demo record na may approved evaluation para sa performance report.

## Slide 11 — Administration, accountability, at recovery

- **Accounts at access.** May member list, HR user management, Employee Portal account provisioning, at access grants. Hiwalay ang authorization para sa employee-record work at evaluation consolidation.
- **Password recovery.** Maaaring mag-request ang employee gamit ang Company ID o username at magmungkahi at magkumpirma ng bagong password. Nire-review ni Admin ang request bago magkabisa ang pagbabago.
- **Configuration.** Maaaring itakda ni Admin ang session timeout, minimum password length, at requirements para sa uppercase, number, at special character.
- **Notifications at audit trail.** Inaabisuhan ang relevant user tungkol sa workflow actions. Sa audit trail, maaaring suriin ang naitalang activity ayon sa access ng portal. May audit export para kay Admin.
- **Backup and Recovery.** May manual at scheduled database backups, pagpipiliang full, schema-only, o data-only, at recovery controls. Sa defense, sapat na ang pagpapakita ng backup list at schedule screen.
- **Profile settings at navigation.** May personal account settings, password change, desktop sidebar preference na hidden o compact, at slide-out navigation sa mobile.

## Slide 12 — Technical overview at pagtatapos

Browser ang interface ng HR at employee. PHP ang nagpapatakbo ng application sa Apache, habang MySQL/MariaDB ang storage ng profiles, assignments, evaluation forms, ratings, approvals, at history. Ang HRIS at Employee Portal ay may magkaibang entry point at gumagamit ng magkakaugnay na records.

**Closing spiel** — “Sa demo, nagsimula tayo sa isang employee record. Ginamit ng system ang kanyang position para matukoy ang evaluation form, at ang reporting line para matukoy ang reviewer. Pagkatapos ng approval, may resultang mababalikan ang employee at may performance data nang magagamit ang HR sa reporting at career planning.”

## Mabilis na live demo · 7 minuto

| Oras | Account at screen | Dapat makita ng panel |
| --- | --- | --- |
| 0:00–1:00 | HR Manager → Employees → CSV preview | Isang fictional employee, Company ID, department, at position. |
| 1:00–2:00 | HR Manager → Evaluation Flow → Templates | Immediate head ng position at ang KRA/behavior weights ng form. |
| 2:00–3:15 | Employee Portal → My Employment → assigned evaluation | Sariling assignment at ang form na tumutugma sa status. Gumamit ng preconfigured account na may open task. |
| 3:15–4:30 | Authorized head → Team Evaluation Packages | Isang member review at ang susunod na approval stage. |
| 4:30–5:30 | HR → Evaluation History → Analytics o Reports | Isang dati nang approved result at ang kaugnay na performance summary. |
| 5:30–6:20 | HR → Career Movements → Succession Planning | Isang transfer request at isang promotion candidate na may target position. |
| 6:20–7:00 | Admin → Access → Audit Trail | Sino ang may grant at anong activity ang naitala. |

**Demo preparation** — Piliin nang maaga ang tatlong records na ipapakita: isang bagong CSV row, isang employee na may pending evaluation, at isang may finalized result. Ang roster CSV ay nagbibigay ng employee profiles. Para sa forms, participants, at reporting heads, may hiwalay na [department evaluation fixtures at dry-run guide](Evaluation_Test/README.md). Kailangang naka-provision ang login account para makapasok bilang employee.

## Mga tanong na maaaring itanong ng panel

**Paano ninyo nalalaman kung sino ang dapat mag-rate?** Ginagamit ang employee status, position, evaluation period, reporting assignment, at workflow permissions. Ipakita ang parehong position sa Evaluation Flow at sa assigned form.

**Kapag in-import ang lumang papel, paano masusuri ang score?** Sa Historical Import, i-review ang employee identifier, period, criteria, at scores. Pagkatapos ma-import, buksan ang evaluation history ng parehong employee.

**Kapag mataas ang rating, promoted na agad?** May candidate review, target position, endorsement, at approval ang Succession Planning. Ang performance evidence ay isa sa mga batayan ng decision.

**Saan puwedeng i-check ang saklaw ng presentation?** Nasa [project overview](README.md) ang documented evaluation periods. Makikita ang role-specific implementation sa [Admin](admin/), [HR Manager](manager/), [HR Supervisor](supervisor/), [HR Staff](staff/), at [Employee Portal](employee/).
