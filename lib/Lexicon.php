<?php
/**
 * Prompturgy — the vocabulary bank.
 *
 * These lists drive three things: the Prompt Doctor's coverage analysis (does
 * this prompt say anything about lighting? about camera?), the offline random
 * conjurer (so the app is fully useful with no LLM at all), and the editor's
 * autocomplete chips.
 *
 * Vocabulary is drawn from tokens that land reliably across every target the
 * app ships a capability profile for.
 *
 * @author  g023 (github.com/g023)
 * @license MIT
 */

declare(strict_types=1);

final class Lexicon
{
    /** @return array<string,array<int,string>> */
    public static function banks(): array
    {
        return [
            'camera' => [
                'extreme close-up', 'close-up', 'macro shot', 'medium close-up', 'medium shot',
                'cowboy shot', 'full body shot', 'wide shot', 'extreme wide establishing shot',
                'low angle shot', 'high angle shot', 'dutch angle', 'overhead top-down view',
                'eye-level portrait', "worm's-eye view", "bird's-eye view", 'over-the-shoulder shot',
                'dynamic tilted framing', 'three-quarter view', 'profile view', 'symmetrical frontal shot',
            ],
            'lens' => [
                'shot on a 35mm lens', 'shot on an 85mm portrait lens', 'shot on a 24mm wide angle lens',
                'shot on a 135mm telephoto lens', 'shot with a tilt-shift lens', 'anamorphic lens flare',
                'shallow depth of field', 'extremely shallow depth of field', 'creamy bokeh',
                'deep focus', 'soft focus', 'sharp focus throughout', 'subtle motion blur',
                'fisheye distortion', 'long exposure', 'shot on Kodak Portra 400', 'shot on Ilford HP5',
            ],
            'lighting' => [
                'golden hour sunlight', 'blue hour twilight', 'soft directional studio lighting',
                'harsh midday sun', 'overcast diffused light', 'dramatic rim lighting',
                'chiaroscuro lighting', 'high-key lighting', 'low-key lighting', 'candlelit glow',
                'neon glow', 'volumetric god rays', 'backlit silhouette', 'split lighting',
                'Rembrandt lighting', 'bioluminescent glow', 'firelight flicker', 'moonlight',
                'practical lights in frame', 'caustic reflections', 'window light falloff',
                'cinematic shafts of light', 'blinding starburst lens flare',
            ],
            'composition' => [
                'rule of thirds composition', 'centered symmetrical composition', 'leading lines',
                'strong foreground framing', 'negative space', 'layered depth', 'diagonal composition',
                'golden ratio composition', 'tight crop', 'wide breathing room',
                'subject isolated against the background', 'reflection in the foreground',
            ],
            'mood' => [
                'serene', 'melancholic', 'euphoric', 'ominous', 'nostalgic', 'triumphant',
                'lonely', 'intimate', 'dreamlike', 'tense', 'playful', 'reverent', 'unsettling',
                'hopeful', 'contemplative', 'electric', 'hushed', 'wistful',
            ],
            'palette' => [
                'warm amber and deep teal palette', 'muted earth tones', 'monochrome greyscale',
                'pastel palette', 'high-contrast black and white', 'sun-bleached palette',
                'jewel tones', 'desaturated cool blues', 'vivid complementary colors',
                'sepia toned', 'neon magenta and cyan', 'soft cream and sage palette',
                'ochre and rust palette', 'iridescent pearlescent tones',
            ],
            'medium' => [
                'photorealistic photograph', 'cinematic film still', 'detailed digital painting',
                'oil painting with visible brushwork', 'watercolour with bleeding edges',
                'graphite pencil sketch', 'ink linework', 'gouache illustration',
                'stylised 3D render', 'octane render', 'claymation still', 'stop-motion diorama',
                'vector flat illustration', 'risograph print', 'woodblock print',
                'charcoal drawing', 'pixel art', 'papercraft layered diorama', 'stained glass',
            ],
            'style' => [
                'editorial fashion photography', 'documentary photojournalism', 'film noir',
                'art nouveau', 'bauhaus', 'brutalist', 'solarpunk', 'cyberpunk', 'dieselpunk',
                'cottagecore', 'baroque', 'ukiyo-e', 'mid-century modern', 'y2k chrome',
                'vaporwave', 'retro-futurism', 'studio ghibli inspired', 'children\'s book illustration',
                'technical blueprint', 'scientific illustration', 'magical realism',
            ],
            'subject' => [
                'a weathered lighthouse keeper', 'a young astronaut botanist', 'an old bookbinder',
                'a street cellist', 'a snow leopard', 'a origami crane the size of a car',
                'a ceramicist at the wheel', 'a lone cyclist', 'a marine biologist in a wetsuit',
                'a barista mid-pour', 'a falconer with a peregrine', 'a glassblower',
                'a child inventor', 'a retired boxer', 'a night-shift nurse', 'a beekeeper',
                'an archivist among stacks', 'a mountain rescue dog', 'a luthier', 'a puppeteer',
                'an abandoned tram', 'a cathedral of coral', 'a greenhouse on stilts',
                'a rain-soaked ramen stall', 'a derelict observatory', 'a floating market',
            ],
            'setting' => [
                'in a fog-drowned harbour', 'inside a sunlit greenhouse', 'on a rooftop at dusk',
                'in a neon-lit alley after rain', 'in a vast library of brass ladders',
                'in a wheatfield before a storm', 'inside a cluttered workshop',
                'on a frozen lake at dawn', 'in a subway car at 3am', 'in a desert salt flat',
                'inside a derelict cinema', 'on a fishing boat in heavy swell',
                'in a bamboo forest in mist', 'inside a cathedral nave', 'in an alpine cable car',
                'on a suburban street in high summer', 'in a volcanic cave system',
            ],
            'detail' => [
                'flyaway hair catching the light', 'dust motes suspended in the beam',
                'rain beading on fabric', 'chipped nail polish', 'steam curling from a cup',
                'frost crystals on glass', 'threadbare cuffs', 'a hairline crack in the glaze',
                'reflections warping across chrome', 'moss creeping into mortar joints',
                'sweat sheen on skin', 'freckles across the bridge of the nose',
                'peeling paint in long strips', 'sand grains clinging to wet skin',
            ],
            'material' => [
                'brushed brass', 'weathered oak', 'hand-thrown stoneware', 'raw concrete',
                'oxidised copper', 'sheer linen', 'cracked leather', 'frosted glass',
                'hammered silver', 'woven rattan', 'polished obsidian', 'boiled wool',
                'carbon fibre', 'mother of pearl', 'aged terracotta',
            ],
            'era' => [
                '1920s', '1950s', '1970s', '1980s', 'near future', 'far future', 'victorian',
                'medieval', 'bronze age', 'contemporary', 'post-industrial', 'antediluvian',
            ],
            'weather' => [
                'heavy rain', 'light drizzle', 'thick fog', 'falling snow', 'dust storm',
                'clear cold air', 'humid haze', 'gathering thunderheads', 'sea spray',
                'petrichor after rain', 'aurora overhead',
            ],
        ];
    }

    /** Coverage buckets used by the Doctor to grade prompt completeness. */
    public static function coverageProbes(): array
    {
        return [
            'subject'     => ['a ', 'an ', 'the ', 'portrait', 'man', 'woman', 'person', 'child', 'creature', 'animal', 'building', 'landscape', 'object', 'figure'],
            'lighting'    => ['light', 'lighting', 'lit', 'sun', 'sunlight', 'shadow', 'glow', 'golden hour', 'neon', 'backlit', 'rim', 'candle', 'moonlit', 'dusk', 'dawn', 'twilight', 'chiaroscuro', 'illuminated'],
            'camera'      => ['shot', 'angle', 'close-up', 'closeup', 'wide', 'macro', 'lens', 'mm', 'depth of field', 'bokeh', 'focus', 'framing', 'view', 'perspective', 'crop', 'portrait', 'sharp', 'blur', 'f/', 'exposure', 'telephoto', 'camera'],
            'composition' => ['composition', 'foreground', 'background', 'centered', 'symmetr', 'rule of thirds', 'negative space', 'leading lines', 'layered', 'frame', 'diagonal', 'silhouette', 'left of', 'right of', 'behind', 'above', 'below', 'overhead', 'low angle', 'high angle', 'eye level', 'fills the', 'edge of'],
            'environment' => ['in a', 'inside', 'on a', 'at a', 'background', 'landscape', 'room', 'street', 'forest', 'city', 'interior', 'exterior', 'sky', 'field', 'studio', 'setting'],
            'style'       => ['style', 'painting', 'photograph', 'render', 'illustration', 'cinematic', 'film', 'anime', 'sketch', 'art', 'print', 'photorealistic', 'watercolour', 'watercolor', '3d'],
            'mood'        => ['mood', 'atmosphere', 'serene', 'melancholic', 'ominous', 'dreamlike', 'nostalgic', 'tense', 'intimate', 'joyful', 'lonely', 'eerie', 'calm', 'dramatic', 'peaceful', 'quiet', 'still', 'unsentimental', 'reverent', 'restless', 'weary', 'tender', 'solemn', 'unsettling', 'hushed'],
            'color'       => ['color', 'colour', 'palette', 'tone', 'hue', 'monochrome', 'pastel', 'vivid', 'muted', 'saturated', 'teal', 'amber', 'sepia', 'desaturated', 'black and white', 'greyscale', 'grayscale', 'contrast', 'warm ', 'cool ', 'ochre', 'crimson', 'indigo', 'olive'],
        ];
    }

    /**
     * How much each coverage bucket is worth. A prompt that names its subject and
     * its light has said most of what a renderer conditions on; mood and colour
     * are refinements. Flat 1/8-per-bucket scoring punishes deliberately spare
     * prose far harder than it deserves.
     *
     * @return array<string,float> weights summing to 1.0
     */
    public static function coverageWeights(): array
    {
        return [
            'subject'     => 0.22,
            'lighting'    => 0.18,
            'camera'      => 0.14,
            'composition' => 0.12,
            'environment' => 0.11,
            'style'       => 0.10,
            'mood'        => 0.07,
            'color'       => 0.06,
        ];
    }

    /** Words that consume tokens without constraining the image. */
    public static function vagueWords(): array
    {
        return [
            'beautiful', 'nice', 'good', 'amazing', 'awesome', 'stunning', 'gorgeous',
            'perfect', 'incredible', 'epic', 'cool', 'interesting', 'wonderful',
            'very', 'really', 'quite', 'somewhat', 'kind of', 'sort of', 'a bit',
            'masterpiece', 'best quality', 'high quality', 'trending on artstation',
            'award winning', '8k', '4k', 'uhd', 'ultra detailed', 'highly detailed',
        ];
    }

    /**
     * Mutually exclusive concept pairs. If both sides appear the renderer has to
     * pick one, and you do not get to choose which.
     *
     * @return array<int,array{0:array<int,string>,1:array<int,string>,2:string}>
     */
    public static function conflicts(): array
    {
        return [
            [['close-up', 'closeup', 'extreme close-up', 'macro shot'], ['wide shot', 'establishing shot', 'extreme wide', 'full body shot'], 'framing'],
            [['shallow depth of field', 'bokeh', 'soft focus'], ['deep focus', 'sharp focus throughout', 'everything in focus'], 'focus'],
            [['daylight', 'golden hour', 'midday sun', 'sunlit', 'bright daylight'], ['night', 'moonlight', 'midnight', 'nighttime', 'after dark'], 'time of day'],
            [['monochrome', 'greyscale', 'grayscale', 'black and white'], ['vivid colors', 'vivid colours', 'vibrant colors', 'rainbow', 'colorful', 'colourful'], 'colour'],
            [['minimalist', 'minimal', 'sparse', 'clean and empty'], ['ornate', 'baroque', 'maximalist', 'intricate details', 'cluttered'], 'density'],
            [['photorealistic', 'photograph', 'documentary photo'], ['anime', 'cartoon', 'cel shaded', 'pixel art', 'flat vector'], 'medium'],
            [['low angle'], ['high angle', 'overhead', 'top-down'], 'camera angle'],
            [['calm', 'serene', 'peaceful', 'tranquil'], ['chaotic', 'frantic', 'violent', 'turbulent'], 'mood'],
            [['summer', 'sweltering', 'heat haze'], ['winter', 'snow', 'frozen', 'blizzard'], 'season'],
            [['empty', 'deserted', 'abandoned'], ['crowded', 'bustling', 'packed with people'], 'occupancy'],
        ];
    }

    /** Tokens the ecosystem treats as negative-prompt staples, by target. */
    public static function negativeStaples(): array
    {
        return [
            'anatomy'  => ['extra fingers', 'fused fingers', 'malformed hands', 'extra limbs', 'deformed', 'mutated', 'bad anatomy', 'disfigured', 'long neck'],
            'quality'  => ['blurry', 'low quality', 'jpeg artifacts', 'compression artifacts', 'pixelated', 'grainy noise', 'oversharpened', 'overexposed', 'washed out'],
            'artefact' => ['watermark', 'signature', 'text', 'logo', 'username', 'frame border', 'cropped', 'out of frame', 'duplicate'],
            'render'   => ['plastic skin', 'waxy skin', 'airbrushed', 'cgi look', 'uncanny', 'doll-like', 'oversaturated'],
        ];
    }

    /** Flatten every bank into one autocomplete list. @return array<int,array{v:string,b:string}> */
    public static function chips(): array
    {
        $out = [];
        foreach (self::banks() as $bank => $vals) {
            foreach ($vals as $v) {
                $out[] = ['v' => $v, 'b' => $bank];
            }
        }
        return $out;
    }
}
