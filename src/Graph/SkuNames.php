<?php

/**
 * -------------------------------------------------------------------------
 * FinOps plugin for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-finops
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Finops\Graph;

/**
 * Noms commerciaux des produits Microsoft les plus courants : Microsoft Graph ne donne qu'un code
 * (skuPartNumber, par exemple SPE_E3). Noms et identifiants repris de la liste officielle, lue en
 * décembre 2026 : https://learn.microsoft.com/en-us/entra/identity/users/licensing-service-plan-reference.
 * Un produit absent de cette liste est affiché avec son code.
 */
final class SkuNames
{
    private const NAMES = [
        '639dec6b-bb19-468b-871c-c5c441c4b0cb' => 'Copilot for Microsoft 365',
        'efccb6f7-5641-4e0e-bd10-b4976e1bf68e' => 'Enterprise Mobility + Security E3',
        'b05e124f-c7cc-45a0-a6aa-8cf78c946968' => 'Enterprise Mobility + Security E5',
        '4b9405b0-7788-4568-add1-99614e613b69' => 'Exchange Online (Plan 1)',
        '19ec0d23-8335-4cbd-94ac-6050e30712fa' => 'Exchange Online (Plan 2)',
        '80b2d799-d2ba-4d2a-8842-fb0d0f3a4b82' => 'Exchange Online Kiosk',
        '061f9ace-7d42-4136-88ac-31dc755f143f' => 'Intune',
        'cdd28e44-67e3-425e-be4c-737fab2899d3' => 'Microsoft 365 Apps for Business',
        'b214fe43-f5a3-4703-beeb-fa97188220fc' => 'Microsoft 365 Apps for Business',
        'c2273bd0-dff7-4215-9ef5-2c7bcfb06425' => 'Microsoft 365 Apps for enterprise',
        '0c266dff-15dd-4b49-8397-2bb16070ed52' => 'Microsoft 365 Audio Conferencing',
        '3b555118-da6a-4418-894f-7df1e2096870' => 'Microsoft 365 Business Basic',
        'dab7782a-93b1-4074-8bb1-0e61318bea0b' => 'Microsoft 365 Business Basic',
        '21502a13-c8dc-4744-be9c-177fd9d2eafc' => 'Microsoft 365 Business Basic (no Teams)',
        'b1f3042b-a390-4b56-ab61-b88e7e767a97' => 'Microsoft 365 Business Basic EEA (no Teams)',
        'cbdc14ab-d96c-4c30-b9f4-6ada7cdc1d46' => 'Microsoft 365 Business Premium',
        '00e1ec7b-e4a3-40d1-9441-b69b597ab222' => 'Microsoft 365 Business Premium (no Teams)',
        'a3f586b6-8cce-4d9b-99d6-55238397f77a' => 'Microsoft 365 Business Premium EEA (no Teams)',
        'f245ecc8-75af-4f8e-b61f-27d8114de5f3' => 'Microsoft 365 Business Standard',
        '5a1c7b8d-0739-4ca8-bf69-ec87e69133ac' => 'Microsoft 365 Business Standard (no Teams)',
        'ac5cef5d-921b-4f97-9ef3-c99076e5470f' => 'Microsoft 365 Business Standard - Prepaid Legacy',
        'ffa3a2a0-3820-462a-aa81-8a4d741f0cba' => 'Microsoft 365 Business Standard EEA (no Teams)',
        'c1f79c29-5d7a-4bec-a2c1-1a76774864c0' => 'Microsoft 365 Business Standard EEA (no Teams)',
        '15f2e9fc-b782-4f73-bf51-81d8b7fff6f4' => 'Microsoft 365 Copilot for Sales',
        '05e9a617-0261-4cee-bb44-138d3ef5d965' => 'Microsoft 365 E3',
        'dcf0408c-aaec-446c-afd4-43e3683943ea' => 'Microsoft 365 E3 (no Teams)',
        '06ebc4ee-1bb5-47dd-8120-11324bc54e06' => 'Microsoft 365 E5',
        '18a4bd3f-0b5b-4887-b04f-61dd0ee15f5e' => 'Microsoft 365 E5 (no Teams)',
        '44575883-256e-4a79-9da4-ebe9acabe2b2' => 'Microsoft 365 F1',
        '66b55226-6b4f-492c-910c-a3b7a3c9d993' => 'Microsoft 365 F3',
        'a809996b-059e-42e2-9866-db24b99a9782' => 'Microsoft Copilot for Microsoft 365',
        '75564b9c-51e8-431c-b8fe-d472d5a545c8' => 'Microsoft Copilot Studio',
        '4b74a65c-8b4a-4fc8-9f6b-5177ed11ddfa' => 'Microsoft Copilot Studio User License',
        '111046dd-295b-4d6d-9724-d52ac90bd1f2' => 'Microsoft Defender for Endpoint',
        '16a55f2f-ff35-4cd5-9146-fb784e3761a5' => 'Microsoft Defender for Endpoint P1',
        'b126b073-72db-4a9d-87a4-b17afe41d4ab' => 'Microsoft Defender for Endpoint P2_XPLAT',
        '4ef96642-f096-40de-a3e9-d83fb2f90211' => 'Microsoft Defender for Office 365 (Plan 1)',
        '3dd6cf57-d688-4eed-ba52-9e40b5468c3e' => 'Microsoft Defender for Office 365 (Plan 2)',
        'd17b27af-3f49-4822-99f9-56a661538792' => 'Microsoft Dynamics CRM Online',
        '078d2b04-f1bd-4111-bbd4-b4b1b354cef4' => 'Microsoft Entra ID P1',
        '84a661c4-e949-4bd2-a560-ed7766fcaf2b' => 'Microsoft Entra ID P2',
        '2ef3064c-c95c-426c-96dd-9ffeaa2f2c37' => 'Microsoft Entra Suite Add-on for Microsoft Entra ID P2',
        'a403ebcc-fae0-4ca2-8c8c-7a907fd6c235' => 'Microsoft Fabric (Free)',
        '99fc2803-fa72-42d3-ae78-b055e177d275' => 'Microsoft Intune Plan 1 A VL',
        'a929cd4d-8672-47c9-8664-159c1f322ba8' => 'Microsoft Intune Suite',
        'f30db892-07e9-47e9-837c-80727f46fd3d' => 'Microsoft Power Automate Free',
        '3227bcb2-8448-4f81-b3c2-8c2074e15a2a' => 'Microsoft Sales Copilot',
        '1f2f344a-700d-42c9-9427-5cea1d5d7ba6' => 'Microsoft Stream',
        '7e74bd05-2c47-404e-829a-ba95c66fe8e5' => 'Microsoft Teams EEA',
        '7e31c0d9-9551-471d-836f-32ee72be4a01' => 'Microsoft Teams Enterprise',
        '710779e8-3d4a-4c88-adb9-386c958d1fdf' => 'Microsoft Teams Exploratory',
        '440eaaa8-b3e0-484b-a8be-62870b9ba70a' => 'Microsoft Teams Phone Resource Account',
        'e43b5b99-8dfb-405f-9987-dc307f34bcbd' => 'Microsoft Teams Phone Standard',
        '6432c818-bcef-43b6-9290-aec052964950' => 'Microsoft Teams Premium',
        '36a0f3b3-adb5-49ea-bf66-762134cf063a' => 'Microsoft Teams Premium Introductory Pricing',
        '4cde982a-ede4-4409-9ae6-b003453c8ea6' => 'Microsoft Teams Rooms Pro',
        '18181a46-0d4e-45cd-891e-60aabd171b4e' => 'Office 365 E1',
        '6fd2c87f-b296-42f0-b197-1e91e994b900' => 'Office 365 E3',
        'c7df2760-2c81-4ef7-b578-5b5392b571df' => 'Office 365 E5',
        '4b585984-651b-448a-9e53-3b10f069cf7f' => 'Office 365 F3',
        'fc14ec4a-4169-49a4-a51e-2c852931814b' => 'Office 365 Small Business Premium',
        '53818b1b-4a27-454b-8896-0dba576410e6' => 'Planner and Project Plan 3',
        'beb6439c-caad-48d3-bf46-0c82871e12be' => 'Planner Plan 1',
        'b30411f5-fea1-4a59-9ad9-3db7c7ead579' => 'Power Apps Premium',
        'eda1941c-3c4f-4995-b5eb-e85a42175ab9' => 'Power Automate Premium',
        'c1d032e0-5619-4761-9b5c-75b6831e1711' => 'Power BI Premium Per User',
        'f8a1db68-be16-40ed-86d5-cb42ce701560' => 'Power BI Pro',
        '09015f9f-377f-4538-bbb5-f75ceb09358a' => 'Project Online Premium',
        '1fc08a02-8b3d-43b9-831e-f76859e04e1a' => 'SharePoint Online (Plan 1)',
        'a9732ec9-17d9-494c-a51c-d6b45b384dcb' => 'SharePoint Online (Plan 2)',
        '0dab259f-bf13-4952-b7f8-7db8f131b28d' => 'Skype for Business PSTN Domestic Calling',
        '52ea0e27-ae73-4983-a08f-13561ebdb823' => 'Teams Premium (for Departments)',
        'ca7f3140-d88c-455b-9a1c-7f0679e31a76' => 'Visio Plan 1',
        '4b244418-9658-4451-a2b8-b5e2b364e9bd' => 'Visio Plan 1',
        '38b434d2-a15e-4cde-9a98-e737c75623e1' => 'Visio Plan 2',
        'c5928f49-12ba-48f7-ada3-0d743a3601d5' => 'Visio Plan 2',
        '6a0f6da5-0b87-4190-a6ae-9bb5a2b9546a' => 'Windows 10/11 Enterprise E3',
        '488ba24a-39a9-4473-8ee5-19291e71b002' => 'Windows 10/11 Enterprise E5',
    ];

    public static function label(string $skuId, string $partNumber): string
    {
        return self::NAMES[$skuId] ?? ($partNumber !== '' ? $partNumber : $skuId);
    }
}
