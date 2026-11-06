declare namespace Konventix {
    namespace Gallery {
        namespace Data {
            export type ExpandedImageData = {
                readonly image: Konventix.Gallery.Data.GalleryImageData;
                readonly total: number;
                readonly previousId: string | null;
                readonly nextId: string | null;
                readonly interactions: Konventix.Platform.Data.Interactions.SubjectInteractionsData;
            };
            export type GalleryChoiceData = {
                readonly id: string;
                readonly name: string;
                readonly state: Konventix.Gallery.Enums.GalleryState;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
            };
            export type GalleryCommentModeData = {
                readonly value: string;
                readonly label: string;
            };
            export type GalleryEditData = {
                readonly id: string;
                readonly brandId: string;
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventId: string | null;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
                readonly commentMode: Konventix.Platform.Enums.CommentMode;
                readonly coverImageId: string | null;
                readonly state: Konventix.Gallery.Enums.GalleryState;
                readonly publishedAt: string | null;
                readonly moving: boolean;
                readonly images: Konventix.Gallery.Data.GalleryImageRowData[];
            };
            export type GalleryHeaderData = {
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventName: string | null;
                readonly eventUrl: string | null;
                readonly imageCount: number;
            };
            export type GalleryImageCaptionInput = {
                readonly caption: string | null;
                readonly altText: string | null;
            };
            export type GalleryImageData = {
                readonly id: string;
                readonly thumbUrl: string;
                readonly largeUrl: string;
                readonly alt: string;
                readonly caption: string | null;
                readonly likeCount: number;
                readonly position: number;
            };
            export type GalleryImageIdsInput = {
                readonly imageIds: string[];
            };
            export type GalleryImageMoveInput = {
                readonly targetGalleryId: string;
                readonly imageIds: string[];
            };
            export type GalleryImagePageData = {
                readonly images: Konventix.Gallery.Data.GalleryImageData[];
                readonly nextCursor: string | null;
            };
            export type GalleryImageRowData = {
                readonly id: string;
                readonly thumbUrl: string | null;
                readonly caption: string | null;
                readonly altText: string | null;
                readonly processingState: Konventix.Gallery.Enums.ImageProcessingState;
                readonly capturedAt: string | null;
                readonly originalFilename: string;
            };
            export type GalleryInput = {
                readonly name: string;
                readonly slug: string;
                readonly description: string | null;
                readonly eventId: string | null;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
                readonly commentMode: Konventix.Platform.Enums.CommentMode;
                readonly coverImageId: string | null;
            };
            export type GalleryOptionData = {
                readonly id: string;
                readonly name: string;
            };
            export type GalleryRowData = {
                readonly id: string;
                readonly name: string;
                readonly brandName: string;
                readonly eventName: string | null;
                readonly visibility: Konventix.Gallery.Enums.GalleryVisibility;
                readonly state: Konventix.Gallery.Enums.GalleryState;
                readonly imageCount: number;
                readonly openReports: number;
                readonly moving: boolean;
            };
            export type GalleryTileData = {
                readonly slug: string;
                readonly name: string;
                readonly eventName: string | null;
                readonly imageCount: number;
                readonly coverUrl: string | null;
                readonly coverAlt: string;
            };
            export type OpenGraphData = {
                readonly title: string;
                readonly description: string | null;
                readonly image: string | null;
                readonly url: string;
            };
            namespace Blocks {
                export type GalleriesBlockData = {
                    readonly mode: 'pick' | 'latest';
                    readonly galleryIds: string[];
                    readonly latest: number;
                    readonly eventId: string | null;
                };
                export type GalleriesBlockResolvedData = {
                    readonly galleries: Konventix.Gallery.Data.Blocks.GalleryPreviewData[];
                };
                export type GalleryPreviewData = {
                    readonly slug: string;
                    readonly name: string;
                    readonly url: string;
                    readonly eventName: string | null;
                    readonly coverUrl: string | null;
                    readonly coverAlt: string;
                    readonly thumbs: { url: string; alt: string }[];
                };
                export type GallerySliderBlockData = {
                    readonly galleryId: string;
                    readonly autoplay: boolean;
                    readonly intervalSeconds: number;
                    readonly showCaptions: boolean;
                    readonly showGalleryLink: boolean;
                };
                export type GallerySliderResolvedData = {
                    readonly found: boolean;
                    readonly galleryName: string | null;
                    readonly galleryUrl: string | null;
                    readonly slides: Konventix.Gallery.Data.Blocks.SlideData[];
                    readonly autoplay: boolean;
                    readonly intervalSeconds: number;
                    readonly showCaptions: boolean;
                    readonly showGalleryLink: boolean;
                };
                export type SlideData = {
                    readonly id: string;
                    readonly url: string;
                    readonly alt: string;
                    readonly caption: string | null;
                };
            }
        }
        namespace Enums {
            export type GalleryState = 'draft' | 'published';
            export type GalleryVisibility = 'public' | 'members' | 'event';
            export type ImageProcessingState = 'pending' | 'ready' | 'failed';
            export type Permission = 'gallery.manage-galleries';
        }
    }
}
