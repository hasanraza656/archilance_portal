<?php

namespace App\Support;

/**
 * Starting content for the hiring module: job categories, grading criteria and everyday interview questions with the
 * kind of answer a good candidate gives. HR can edit, add and hide all of it in the Question bank.
 */
class HiringSeed
{
    /** slug => name */
    public static function categories(): array
    {
        return [
            'architecture' => 'Architecture & Design',
            'bim-revit' => 'BIM / Revit Modeling',
            'cad-drafting' => 'CAD Drafting',
            'structural-mep' => 'Structural & MEP',
            'interior' => 'Interior Design',
            'visualization' => '3D Visualization & Rendering',
            'coordination' => 'Project Coordination',
            'admin-hr' => 'Admin & HR',
            'accounts' => 'Accounts & Finance',
            'sales-marketing' => 'Sales & Marketing',
            'software-it' => 'Software & IT',
        ];
    }

    /** name, hint, weight  (used for every job unless a category adds its own) */
    public static function criteria(): array
    {
        return [
            ['Technical skill', 'Knows the work and does it correctly', 3],
            ['Software knowledge', 'Comfortable with the tools we use', 2],
            ['Problem solving', 'Thinks clearly when something goes wrong', 2],
            ['Communication', 'Clear English, listens, explains simply', 2],
            ['Experience fit', 'Past work matches what we need', 2],
            ['Attitude & teamwork', 'Positive, takes feedback, works with others', 1],
            ['Professionalism', 'On time, prepared, respectful', 1],
        ];
    }

    /** category slug (or '*' for every job) => [topic, level, question, answer] */
    public static function questions(): array
    {
        return [
            '*' => [
                ['Introduction', 'basic', 'Please introduce yourself and tell us about your recent work.', 'Short, clear story: studies/experience, last role, what they did day to day. Listen for specific projects, not only job titles.'],
                ['Motivation', 'basic', 'Why do you want to work with us?', 'Mentions the work, learning, remote setup. A good answer shows they read about the company instead of a generic reply.'],
                ['Remote work', 'basic', 'How do you stay productive when working from home?', 'Fixed routine, quiet workspace, tracks tasks, communicates early. We use a time tracker with screenshots: ask if they are comfortable with it.'],
                ['Time tracking', 'basic', 'Are you comfortable using a time tracker that records screenshots while you work?', 'Should say yes without hesitation. Hesitation here is worth a note.'],
                ['Availability', 'basic', 'When can you start, and which working hours suit you?', 'Notice period, overlap with US hours if needed, stable internet and power backup.'],
                ['Internet & setup', 'basic', 'What laptop and internet connection will you work on?', 'Laptop specs enough for the software, reliable internet, backup connection.'],
                ['Salary', 'basic', 'What is your expected salary, and what is your current one?', 'Note both. Do not promise anything in the interview; discuss the offer afterwards.'],
                ['Communication', 'medium', 'Tell us about a time a client or manager was unhappy with your work. What did you do?', 'Owns the mistake, fixes it, learns from it. Avoid blaming others.'],
                ['Deadlines', 'medium', 'How do you handle several deadlines on the same day?', 'Prioritises, tells the manager early, asks for help, does not stay silent.'],
                ['Feedback', 'medium', 'How do you react when your work is corrected?', 'Welcomes it, asks questions, applies it. Defensive answers are a warning sign.'],
            ],
            'architecture' => [
                ['Design process', 'basic', 'Walk us through how you take a project from client brief to drawings.', 'Brief, site and codes, concept, schematic design, design development, construction documents. Mentions client feedback rounds.'],
                ['Codes', 'medium', 'How do you make sure a design follows building codes and regulations?', 'Checks local code early, egress, fire rating, accessibility, setbacks; asks senior or consultant when unsure.'],
                ['Software', 'basic', 'Which design software do you use every day, and how good are you with each?', 'Revit/AutoCAD/SketchUp/Rhino; asks for honest level and a recent example for each.'],
                ['Drawings', 'medium', 'What goes into a good set of construction drawings?', 'Plans, sections, elevations, details, schedules, notes, consistent sheet numbering, clear dimensions, coordinated with structure and MEP.'],
                ['Coordination', 'advanced', 'How do you coordinate with structural and MEP consultants?', 'Shares models/drawings regularly, clash checks, issue log, clear responsibilities.'],
            ],
            'bim-revit' => [
                ['Revit basics', 'basic', 'What is the difference between a family, a type and an instance in Revit?', 'Family = the object definition, type = a size/variant of it, instance = one placed copy with its own parameters.'],
                ['Revit worksets', 'medium', 'How do worksharing and worksets work, and why use them?', 'Several people edit one central model; worksets divide the model; sync with central regularly; borrow/own elements.'],
                ['Families', 'medium', 'How would you build a parametric door family that can change width and height?', 'Reference planes, dimensions with labels, parameters, flex test the family, add type catalog if needed.'],
                ['Clashes', 'advanced', 'How do you find and solve clashes between architecture, structure and MEP?', 'Navisworks or Revit interference check, review meetings, issue list, assign owners, re-run after fixes.'],
                ['LOD', 'medium', 'What does LOD 300 mean compared to LOD 200?', 'LOD 200 = approximate size/shape/location; LOD 300 = accurate geometry and location suitable for construction documents.'],
                ['Model health', 'medium', 'How do you keep a large Revit model fast and clean?', 'Purge unused, audit, limit imported CAD, manage views and links, watch warnings, split models by discipline.'],
            ],
            'cad-drafting' => [
                ['AutoCAD basics', 'basic', 'What is the difference between model space and paper space?', 'Model space = full-size drawing; paper space = layouts with viewports and scales for printing.'],
                ['Layers', 'basic', 'How do you organise layers and why does it matter?', 'Standard naming, colours/linetypes by purpose, easy to freeze and plot; follow the office standard.'],
                ['Xrefs', 'medium', 'When and how do you use external references (Xrefs)?', 'Shared base plans, one change updates everywhere, attach vs overlay, relative paths.'],
                ['Plotting', 'basic', 'How do you make sure drawings print at the correct scale?', 'Layout viewport scale, plot style table, plot to scale, test print a known dimension.'],
                ['Accuracy', 'medium', 'How do you check your drawing for mistakes before sending it?', 'Checklist, dimension check, compare with markup, peer review, audit and purge.'],
            ],
            'structural-mep' => [
                ['Load paths', 'medium', 'Explain how loads travel from the roof to the foundation in a simple building.', 'Roof/slab to beams, beams to columns/walls, down to footings and soil.'],
                ['Coordination', 'medium', 'What problems appear when MEP and structure are not coordinated?', 'Pipes/ducts through beams, low ceilings, rework on site; solved by early clash detection.'],
                ['Standards', 'medium', 'Which codes and standards do you usually work with?', 'Names real standards used in their region (ACI, ASCE, IBC, NEC, ASHRAE, etc.) and how they apply them.'],
                ['Software', 'basic', 'Which analysis or design tools have you used (e.g., ETABS, SAFE, Revit MEP, AutoCAD MEP)?', 'Honest level and a real example project for each.'],
            ],
            'interior' => [
                ['Concept', 'basic', 'How do you develop a design concept and present it to a client?', 'Mood board, layout options, materials, 3D views; explains reasons not just looks.'],
                ['Space planning', 'medium', 'How do you plan furniture for a small room?', 'Circulation first, scale furniture, multi-use pieces, lighting, storage.'],
                ['Materials', 'medium', 'How do you choose materials and finishes for a high-traffic space?', 'Durability, cleaning, cost, fire/safety rating, lead time, client taste.'],
                ['Software', 'basic', 'Which tools do you use for layouts and visuals?', 'AutoCAD/SketchUp/3ds Max/Revit/Photoshop; asks to share screen and show a recent file.'],
            ],
            'visualization' => [
                ['Rendering workflow', 'basic', 'Describe your workflow from a 3D model to a final image.', 'Clean model, materials, lighting, camera, test renders, final render, post-production.'],
                ['Lighting', 'medium', 'How do you light an interior scene so it looks natural?', 'Sun/sky for daylight, area lights, correct exposure, avoid overly bright or flat results.'],
                ['Render time', 'medium', 'A render takes too long. What do you check?', 'Resolution, sampling/noise limit, heavy geometry, proxies, reflective materials, denoiser.'],
                ['Software', 'basic', 'Which render engines do you use (V-Ray, Corona, Enscape, Lumion, D5)?', 'Honest level; ask them to describe one recent image they are proud of.'],
            ],
            'coordination' => [
                ['Planning', 'basic', 'How do you plan and track a project with many tasks and people?', 'Task list with owners and dates, regular updates, flags risks early.'],
                ['Client updates', 'medium', 'How often and how do you update clients?', 'Regular, short, clear updates; honest about delays; written summary after calls.'],
                ['Conflicts', 'medium', 'Two team members disagree on how to do a task. What do you do?', 'Listens to both, checks requirements, decides or escalates quickly, keeps it respectful.'],
                ['Tools', 'basic', 'Which project tools have you used (Asana, ClickUp, Trello, Excel)?', 'Real examples of how they used them.'],
            ],
            'admin-hr' => [
                ['Recruitment', 'basic', 'Walk us through how you would hire for a new role.', 'Role description, sourcing, screening, interviews, references, offer, onboarding.'],
                ['Confidentiality', 'basic', 'How do you handle confidential employee information?', 'Need-to-know, no sharing on chat, secure files, shows integrity.'],
                ['Conflict', 'medium', 'An employee complains about a colleague. What are your steps?', 'Listen privately, document, hear both sides, follow policy, follow up.'],
                ['Excel', 'basic', 'How comfortable are you with Excel or Google Sheets for reports?', 'Filters, formulas, pivot tables; ask for a quick practical example.'],
            ],
            'accounts' => [
                ['Bookkeeping', 'basic', 'What is the difference between debit and credit?', 'Debit increases assets/expenses, credit increases liabilities/income/equity; every entry balances.'],
                ['Reconciliation', 'medium', 'How do you reconcile a bank account?', 'Match statement to ledger, find differences (timing, errors), adjust, sign off.'],
                ['Payroll', 'medium', 'What steps do you follow to process monthly payroll?', 'Attendance/leave, gross to net, deductions, approvals, payment, payslips, records.'],
                ['Software', 'basic', 'Which accounting software have you used (QuickBooks, Xero, Excel)?', 'Real examples, month-end routine.'],
            ],
            'sales-marketing' => [
                ['Lead generation', 'basic', 'How do you find new clients for a service business?', 'LinkedIn, referrals, outreach, content; tracks leads in a sheet or CRM.'],
                ['Follow up', 'medium', 'A lead stops replying. What do you do?', 'Polite follow-ups spaced out, adds value, then closes the loop.'],
                ['Pitch', 'medium', 'Pitch our services to a small architecture firm in two minutes.', 'Focus on their problem (capacity, deadlines, cost), benefit, proof, clear next step.'],
                ['Tools', 'basic', 'Which marketing or CRM tools have you used?', 'Real examples with results (numbers).'],
            ],
            'software-it' => [
                ['Debugging', 'medium', 'Describe how you find the cause of a bug you cannot reproduce easily.', 'Logs, isolate, add checks, reproduce with data, bisect, fix and add a test.'],
                ['Web basics', 'basic', 'Explain what happens when you open a website in a browser.', 'DNS, request, server response, HTML/CSS/JS, rendering.'],
                ['Databases', 'medium', 'When would you add an index to a table?', 'Columns used in WHERE/JOIN/ORDER on large tables; trade-off is slower writes and more space.'],
                ['Security', 'medium', 'How do you protect user passwords and private data?', 'Hashing (bcrypt/argon), HTTPS, least access, never log secrets, validate input.'],
            ],
        ];
    }
}
