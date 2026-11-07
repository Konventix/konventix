declare namespace Konventix {
    namespace Faq {
        namespace Data {
            export type FaqCategoryEditData = {
                readonly id: string;
                readonly title: string;
                readonly slug: string;
                readonly description: string;
                readonly published: boolean;
            };
            export type FaqCategoryInput = {
                readonly title: string;
                readonly slug: string | null;
                readonly description: string | null;
                readonly published: boolean;
            };
            export type FaqCategoryOptionData = {
                readonly id: string;
                readonly title: string;
            };
            export type FaqCategoryPublicData = {
                readonly id: string;
                readonly slug: string;
                readonly title: string;
                readonly description: string | null;
                readonly entries: Konventix.Faq.Data.FaqEntryPublicData[];
            };
            export type FaqCategoryRowData = {
                readonly id: string;
                readonly title: string;
                readonly slug: string;
                readonly entryCount: number;
                readonly published: boolean;
                readonly publishedAt: string | null;
            };
            export type FaqEntryEditData = {
                readonly id: string;
                readonly categoryId: string;
                readonly question: string;
                readonly slug: string;
                readonly answer: string;
                readonly visibility: Konventix.Faq.Enums.FaqVisibility;
                readonly published: boolean;
            };
            export type FaqEntryInput = {
                readonly question: string;
                readonly slug: string | null;
                readonly answer: string;
                readonly visibility: string;
                readonly published: boolean;
                readonly categoryId: string | null;
            };
            export type FaqEntryPublicData = {
                readonly id: string;
                readonly slug: string;
                readonly question: string;
                readonly answerHtml: string;
                readonly visibility: string;
            };
            export type FaqEntryRowData = {
                readonly id: string;
                readonly question: string;
                readonly slug: string;
                readonly visibility: Konventix.Faq.Enums.FaqVisibility;
                readonly published: boolean;
            };
        }
        namespace Enums {
            export type FaqVisibility = 'public' | 'members';
            export type Permission = 'faq.manage-entries';
        }
    }
}
